# 365CMS Projektdokumentation | CMSFILESTRUCTUR
> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable | **Schema:** v38

## Table of contents | Inhaltsverzeichnis

- [Purpose](#purpose--zweck)
- [Counts](#counts--bestandszahlen)
- [Area roles](#area-roles--kurzbeschreibung-der-bereiche)
- [Root files](#root-files--root-dateien)
- [config](#config)
- [core](#core)
- [includes](#includes)
- [lang](#lang)
- [install](#install)
- [member](#member)
- [plugins](#plugins)
- [themes](#themes)
- [assets](#assets)
- [admin](#admin)
- [Other runtime directories](#other-runtime-directories--weitere-runtime-verzeichnisse)

---

## Purpose | Zweck

**English**

This file is the **CMS runtime inventory** for `CMS/`, with file counts per area.

Out of scope for a full file listing: deep vendor trees (large library trees under `CMS/assets/` such as `dompdf`, `htmlpurifier`, `tabler`, `editorjs`). Those directories exist and are loaded at runtime; listing every vendor file is not useful for GitHub readers.

**Deutsch**

Diese Datei ist das **CMS-Runtime-Inventar** für `CMS/`, mit Dateizahlen je Bereich.

Nicht vollständig ausgerollt: tiefe Vendor-Bäume (große Bibliotheksbäume unter `CMS/assets/` wie `dompdf`, `htmlpurifier`, `tabler`, `editorjs`). Diese Verzeichnisse existieren und werden zur Laufzeit geladen; jede Vendor-Datei aufzulisten ist für GitHub-Leser nicht sinnvoll.

---

## Counts | Bestandszahlen

**English**

Versioned files per area (`git ls-files CMS/<area>`; generated uploads and logs are not counted):

**Deutsch**

Versionierte Dateien je Bereich (`git ls-files CMS/<bereich>`; erzeugte Uploads und Logs zählen nicht):

| Area / Bereich | Files / Dateien |
|---|---:|
| `CMS/admin/` | 552 |
| `CMS/assets/` | 2880 (mostly bundled libraries; 91 of them generated `.min` files and the admin icon subset) |
| `CMS/core/` | 952 |
| `CMS/themes/` | 39 |
| `CMS/member/` | 19 |
| `CMS/plugins/` | 16 |
| `CMS/includes/` | 16 |
| `CMS/install/` | 11 |
| `CMS/config/` | 3 |
| `CMS/lang/` | 2 |
| `CMS/views/` | 37 |
| `CMS/licenses/` | 17 |
| `CMS/assets/css/` | 47 stylesheets |
| `CMS/assets/js/` | 81 scripts + 37 ES modules (`admin-shell/`, `captcha/`, `community/`, `editor-blocks/`, `member/`, `post-editor/`) |

Minified companions / Minifizierte Begleiter (since/seit 4.3.6): next to every own admin source matching `css/admin*.css`, `css/editor-ui.css`, `js/admin*.js`, `js/editor-*.js` and `js/editor-blocks/*.js` lies a generated `*.min.css` or `*.min.js` (`CMS\Services\AdminAssetMinifier`). They are not counted or listed above; `cms_asset_url()` serves them while they match their source. / Neben jeder eigenen Admin-Quelle aus diesen Mustern liegt eine erzeugte Datei `*.min.css` bzw. `*.min.js`; sie sind oben nicht gezählt und nicht einzeln genannt. Icon subset / Icon-Teilmenge: `tabler-icons/tabler-icons.admin.css` holds only the Tabler icon classes named in the code (`CMS\Services\AdminIconSubset`); generated together with the minified files. / enthält nur die im Code genannten Tabler-Icon-Klassen und wird mit den minifizierten Dateien erzeugt.

---

## Area roles | Kurzbeschreibung der Bereiche

**English** / **Deutsch**

| Path | English | Deutsch |
|---|---|---|
| `CMS/` | runtime root, entry points, metadata | Runtime-Wurzel, Einstiege, Metadaten |
| `CMS/admin/` | backend entries, modules, views, partials | Backend-Einstiege, Module, Views, Partials |
| `CMS/assets/` | CSS, JS, bundled libraries | CSS, JS, gebündelte Bibliotheken |
| `CMS/config/` | app and media configuration | App- und Medienkonfiguration |
| `CMS/core/` | bootstrap, routing, services, auth | Bootstrap, Routing, Services, Auth |
| `CMS/includes/` | helpers and WordPress-compat shims | Hilfsfunktionen und WP-Kompatibilität |
| `CMS/install/` | installer service, controller, views | Installer-Service, Controller, Views |
| `CMS/lang/` | `de.yaml`, `en.yaml` | Sprachdateien `de.yaml`, `en.yaml` |
| `CMS/member/` | member dashboard and related pages | Mitgliederbereich |
| `CMS/plugins/` | installed plugins | installierte Plugins |
| `CMS/themes/` | installed themes | installierte Themes |
| `CMS/logs/` | log directory (`LOG_PATH`) | Log-Verzeichnis (`LOG_PATH`) |
| `CMS/cache/` | runtime-created cache directory | zur Laufzeit angelegtes Cache-Verzeichnis |
| `CMS/backups/` | local backups | lokale Backups |
| `CMS/uploads/` | upload target | Upload-Ziel |
| `CMS/views/` | extra views (`auth/`, `community/`, `downloads/`, `feeds/`, `knowledgebase/`, `member/`, `newsletter/`, `partials/`) | zusätzliche Views (`auth/`, `community/`, `downloads/`, `feeds/`, `knowledgebase/`, `member/`, `newsletter/`, `partials/`) |

---

## Root files | Root-Dateien

**English** / **Deutsch**

Verified files in `CMS/`:

- `.htaccess`
- `cli.php` (4.3.0: console, CLI only / Konsole, nur Kommandozeile)
- `update-recover.php` (4.3.4: recovery after an aborted core swap, CLI only / Wiederherstellung nach abgebrochenem Core-Tausch, nur Kommandozeile)
- `config.php`
- `cron.php`
- `index.php`
- `install.php`
- `LICENSE` (AGPL-3.0-or-later)
- `orders.php`
- `THIRD-PARTY-NOTICES.md` (Lizenzen der eingebundenen Komponenten / third-party licences)
- `update.json`
- `update.php`

Not versioned / nicht versioniert: `robots.txt`, written at runtime when saved under SEO → Sitemap & robots.txt / wird zur Laufzeit erzeugt, wenn sie unter SEO → Sitemap & robots.txt gespeichert wird.

Versioned directories at this level: `admin`, `assets`, `backups`, `config`, `core`, `includes`, `install`, `lang`, `licenses`, `logs`, `member`, `plugins`, `themes`, `uploads`, `views`. `cache/` and `private/` are created at runtime; `marketplace/` exists only on marketplace hosts.

---

## config

**English** / **Deutsch**

| File | Purpose / Zweck |
|---|---|
| `config/.htaccess` | block direct web access / direkter Webzugriff gesperrt |
| `config/app.php` | application configuration template / App-Konfigurations-Template |
| `config/media-meta.json` | media metadata / Medien-Metadaten |

---

## core

**English**

Root classes in `CMS/core/`:

**Deutsch**

Root-Klassen in `CMS/core/`:

- `Api.php`
- `AuditLogger.php`
- `Auth.php`
- `autoload.php`
- `Bootstrap.php`
- `CacheManager.php`
- `ConfigCustomConstants.php` (seit 4.3.6: übernimmt beim Neuschreiben von `config/app.php` Konstanten, die die Vorlage nicht kennt)
- `Container.php`
- `core-root-entries.json` (seit 4.3.6: Core-Einträge der obersten CMS-Ebene, `entries` und `obsolete`; nur diese entfernt der Core-Updater, `obsolete` seit 4.5.1 nur mit Beleg am Inhalt)
- `Database.php`
- `DatabaseUpdateRunner.php`
- `Debug.php`
- `Hooks.php`
- `Json.php`
- `Logger.php`
- `MigrationManager.php`
- `PageManager.php`
- `PlainText.php`
- `PluginManager.php`
- `Router.php`
- `SchemaManager.php` (`SCHEMA_VERSION = 'v38'` seit 4.6.2, v37 seit 4.6.1, v36 seit 4.6.0, v35 seit 4.5.4, v34 seit 4.5.3, v33 seit 4.5.2, v32 seit 4.5.1, v31 seit 4.5.0, v30 seit 4.4.0, v29 seit 4.3.6; `FEATURE_TABLES_V26`, `FEATURE_TABLES_V27`, `FEATURE_TABLES_V28`, `FEATURE_TABLES_V29`, `FEATURE_TABLES_V30`, `FEATURE_TABLES_V31`, `FEATURE_TABLES_V32`, `FEATURE_TABLES_V33`, `FEATURE_TABLES_V34`, `FEATURE_TABLES_V35`, `FEATURE_TABLES_V37`, `FEATURE_TABLES_V38`)
- `Security.php`
- `Slug.php`
- `SubscriptionManager.php`
- `TableOfContents.php`
- `ThemeManager.php`
- `Totp.php`
- `VendorRegistry.php`
- `Version.php` (`CURRENT`, `RELEASE_DATE`, `MIN_PHP = '8.4.1'`)
- `WP_Error.php`

Subdirectories:

| Path | Contents / Inhalt |
|---|---|
| `core/Auth/` | `AuthManager.php`, `LDAP/LdapAuthProvider.php`, `MFA/BackupCodesManager.php`, `MFA/TotpAdapter.php`, `Passkey/WebAuthnAdapter.php`; `SSO/` (Entra ID): `DatabaseIdentityStore.php`, `EntraIdProvider.php`, `EntraSettings.php`, `EntraSsoService.php`, `IdentityLinker.php`, `IdentityStoreInterface.php`, `OidcFlowState.php`, `OidcProviderInterface.php` |
| `core/Cli/` | `AbstractCommand.php`, `Application.php`, `Command.php`, `Input.php`, `Output.php`, `OutputCapture.php` (4.3.3: stray output / Ausgaben neben Output abfangen), `PluginCommands.php` (plugin commands / Plugin-Befehle, `cms_cli_commands`), `SecretInput.php` (password from STDIN / Passwort von STDIN), `UsageException.php` (4.3.0: console framework for `cli.php` / Rahmen der Konsole); `Commands/`: `AlertsAckCommand.php`, `AlertsCheckCommand.php`, `AlertsListCommand.php`, `AlertsResolveCommand.php` (4.3.3), `AlertsTestCommand.php`, `BackupCreateCommand.php`, `BackupListCommand.php`, `BackupOffsiteRetryCommand.php`, `BackupRunDueCommand.php`, `BackupRestoreCommand.php`, `BackupVerifyCommand.php`, `CacheClearCommand.php`, `CheckCommand.php`, `CronRunCommand.php`, `CronStatusCommand.php`, `DiagnoseCommand.php`, `MaintenanceCommand.php`, `OpcacheResetCommand.php`, `QueueReleaseStaleCommand.php`, `QueueRunCommand.php`, `QueueStatusCommand.php`, `RetentionRunCommand.php`, `SchemaStatusCommand.php`, `SchemaUpdateCommand.php`, `SearchReindexCommand.php`, `SitemapRegenerateCommand.php`, `StatusCommand.php`, `UpdateCheckCommand.php`, `UpdatePreflightCommand.php`, `UserCreateCommand.php`, `UserLookup.php`, `UserMfaResetCommand.php`, `UserResetPasswordCommand.php`, `UserUnlockCommand.php`, `WebhooksDeliverCommand.php`; 4.3.0: `CommunityRecountCommand.php`; 4.3.6: `MediaRepairPathsCommand.php` (`media:repair-paths`), `MediaRepairReferencesCommand.php` (4.3.11) |
| `core/Contracts/` | interfaces (cache, DB, logger, …) |
| `core/Db/` | `SchemaTrackingPdo.php` (4.3.6: PDO connection of `CMS\Database` that reports DDL to the existence cache / PDO-Verbindung, die DDL an den Existenz-Cache meldet) |
| `core/Http/` | `AliasHostRewriter.php` (4.5.1: assets on other domains / Dateien bei Aufruf über andere Domains), `BulkAction.php` (4.5.1: bulk actions of admin lists / Mehrfachauswahl der Admin-Listen), `Client.php` (HTTP client with SSRF protection / HTTP-Client mit SSRF-Schutz), `InlineStyleRewriter.php`, `PublicPageOptimizer.php` and `PrefetchRequest.php` (4.4.0: loading behaviour of public pages / Ladeverhalten öffentlicher Seiten), `MediaOutputRewriter.php` (4.4.1: focal point and replaced files / Fokuspunkt und ersetzte Dateien), `MatrixForm.php` (4.4.6: saves only changed rights of the role and forum matrix / speichert nur geänderte Rechte der Rollen- und Forenmatrix), `ListPagination.php` (4.3.6: page number and page size of admin lists / Seitenzahl und Seitengröße der Admin-Listen), `Request.php`, `SessionLock.php` |
| `core/Member/` | `PluginDashboardRegistry.php`, `MemberI18n.php`, `MemberSanitizer.php` (member-area texts and input sanitising / Texte und Eingabebereinigung des Mitgliederbereichs) |
| `core/Ops/` | `JobLock.php`, `JobLockException.php`, `OpcacheResetRequest.php` (4.3.2), `OpsContext.php`, `Preflight.php`, `PreflightReport.php`, `Redactor.php`, `RunResult.php` (4.3.0: job locks, pre-flight checks, run results, redaction / Betriebssperren, Vorprüfung, Laufergebnis, Redigieren) |
| `core/Routing/` | `AdminRouter.php`, `ApiRouter.php`, `MemberRouter.php`, `PublicRouter.php`, `SsoRouter.php` (4.1.0, Entra ID), `PaymentRouter.php` (4.1.0, `/payments/webhook/*`, `/payments/return/*`), `ThemeArchiveRepository.php`, `ThemeRouter.php`, `ContentVisibility.php` (4.3.6, Sichtbarkeit privater und unveröffentlichter Inhalte), `ContentGate.php` (4.6.1, Einzelansicht: Sichtbarkeit und Zugriffsregel), `RedirectGate.php` (4.6.1, Weiterleitungen auf nicht öffentliche Inhalte) |
| `core/Services/` | domain services (see [FILELIST.md](FILELIST.md) and [DEVLIST.md](DEVLIST.md)) |

Service PHP files currently present at `core/Services/` root include: `AccountPrivacyExport`, `AdminAssetMinifier`, `AdminIconSubset`, `AdminListIcons` (4.3.6), `AdminNavigationService`, `AdminNoticeService`, `AdminSiteContextService`, `AdminToolbarService`, `AdminUiPreferenceService`, `AnalyticsService`, `AntispamService`, `AssetOptimizerService`, `AzureMailTokenProvider`, `BackupService`, `BatchJobService`, `CmsAuthPageService`, `CommentService`, `ContentChangesService`, `ContentEditPermission`, `ContentLocalizationService`, `ContentMediaPlacementService`, `CookieConsentService`, `CoreModuleService`, `CoreWebVitalsService`, `CronExpressionAdapter`, `CronRunnerService`, `CryptoService`, `CsvExchange`, `DashboardService`, `DataRetentionService`, `EditorialCalendarService`, `EditorJsRenderer`, `EditorJsService`, `EditorService`, `EmailChangeService`, `EmailVerificationService`, `EnvironmentInfoService`, `ErrorReportService`, `FeatureUsageService`, `FeedService`, `FieldConditions` (4.4.0), `FileUploadService`, `FixedTextTranslator` (4.4.4), `GraphApiService`, `ImageService`, `IndexingService`, `IntegratedPluginService`, `JwtService`, `LandingPageService`, `LocalFontStyles` (4.4.0), `LoginThrottleSettings`, `MailLogService`, `MailQueueService`, `MailService`, `MarketplaceEndpoints`, `MediaDeliveryService`, `MediaService`, `MediaUsageService`, `MemberContentService`, `MemberService`, `MessageService`, `MonitoringTrendService`, `NotificationService`, `OpcacheWarmupService`, `OptionStore`, `PageTemplateService`, `PdfService`, `PerformanceSafetyNetService`, `PermalinkService`, `PluginSiteAssignmentService`, `PostPublishChecklistService`, `PostRevisionService`, `PostViewCounter`, `PrivacyExportFiles`, `PrivateStorageService`, `PurifierService`, `RedirectService`, `RevisionMaintenanceService` (4.3.9), `RoleReferences` (4.4.6), `SearchService`, `SecurityAlertService`, `SecurityRuntimeService`, `SeoAnalysisService`, `SEOService`, `SeoTrendService`, `SiteTimeZone` (4.4.0), `SettingsService`, `SitemapService`, `SiteSearchService`, `SiteTableService`, `StatusService`, `SystemService`, `ThemeCustomizer`, `TrackingService`, `TranslationService`, `TranslationStatusService`, `TrustedProxyService`, `UpdateService`, `UserDataEraser`, `UserDataExporter`, `UserService`, `VisitorKey`, `WeakEncryptionKeyException`.

Service subfolders: `Accessibility/`, `AdminLists/`, `AdminMenu/`, `AI/`, `Alerts/`, `Backup/`, `Community/`, `Content/`, `ContentTypes/`, `Cookies/`, `Downloads/`, `EditorJs/`, `Exchange/`, `FeatureHooks/`, `Feed/`, `Forms/`, `Incident/`, `Knowledgebase/`, `Landing/`, `Legal/`, `Links/`, `Media/`, `Newsletter/`, `Payments/`, `Performance/`, `PluginMigration/`, `PublicApi/`, `PublicUpload/`, `Retention/`, `ReusableBlocks/`, `Schema/`, `Search/`, `Security/`, `SEO/`, `SiteTable/`, `Timeline/`, `Trash/`, `Update/`, `Webhooks/`, `Video/`, `ViewAs/`, `WebServer/`.

Identität, Medien, Redaktion, Betrieb / Identity, media, editorial, operations:

- `Services/Community/` (community module / Community-Modul, 4.2.0): `Support/` (settings, capabilities, URLs, rendering, cursor, transaction and read-scope helpers; 4.3.3: recount hint / Hinweis zur Neuberechnung), `Repository/` (categories, forums, topics, posts, read states, members, bans, reports, subscriptions, reactions, attachments, drafts, trash and search; 4.3.0: `RecountRepository` for `community:recount`), `Service/` (access, writing, moderation, sanctions, notifications, reactions, ranks, uploads, drafts, profiles, search and media extraction; 4.3.0: `CounterRecount` recomputes counters / Zähler neu berechnen), and `Http/` (`PublicController`, `ComposeController`, `AttachmentController`, `ApiController`). Root integration files include `CommunityContentProvider`, `CommunityLegal`, `CommunityMemberSection`, `CommunityPrivacy` and `CommunityRetention`. Betrieb und Architektur: [admin/community/README.md](admin/community/README.md), [member/COMMUNITY.md](member/COMMUNITY.md).
- `Services/Update/`, `OwnFileKeeper.php` (own files found in replaced folders, 4.5.1 / eigene Dateien aus ersetzten Ordnern sichern)
- `Services/Cookies/` (page “Cookies and services” / Seite „Cookies und Dienste“, 4.5.2): `CoreCookies.php`, `CookieInventory.php`, `CookiePage.php`, `CookiePageController.php`, `CookiePageView.php`, `CookiePageOutput.php`, `CookieTexts.php`
- `Services/PublicUpload/` (upload page / Upload-Seite, 4.5.2): `InvitationLink.php`, `PublicUploadSettings.php`, `UploadAccess.php`, `UploadGrant.php`, `UploadInbox.php`, `UploadIntake.php`, `UploadInvitationMailer.php`, `UploadInvitationService.php`, `UploadLimits.php`, `UploadNotifier.php`, `UploadPage.php`, `UploadPageController.php`, `UploadRepository.php`, `UploadText.php`, `UploadTypePolicy.php`
- `Services/Downloads/Github/` (reading GitHub / Abruf von GitHub, 4.5.3): `GithubAddress.php`, `GithubClient.php`, `GithubException.php`, `GithubRateLimit.php`, `GithubText.php`, `GithubToken.php` (access key / Zugangsschlüssel), `GithubTree.php`, `GithubTreeCache.php`; `ImageSuggestions.php` (image suggestions / Bildvorschläge); connections and sync / Verbindungen und Abgleich: `EntryPlanner.php`, `EntryWriter.php`, `ReleaseMapper.php`, `SourceAlerts.php`, `SourceException.php`, `SourceFields.php`, `SourceItems.php`, `SourceRepository.php`, `SourceRunRetention.php` (retention of reports / Aufbewahrung der Berichte), `SourceService.php`, `SourceSettings.php`, `SourceSync.php`, `TargetReader.php`
- `Services/Security/`, `AdminFormGuard.php` (expired or oversized admin forms without losing input, 4.4.6 / abgelaufene und zu große Verwaltungsformulare), `PasswordPolicyService.php` (password policy, history, maximum age / Passwort-Richtlinie, Historie, Höchstalter), `LoginLockoutService.php` (lift one account's login lockout, 4.3.0 / Anmeldesperre eines Kontos aufheben), `MfaEnforcementService.php` (role-based MFA enforcement / rollenbasierter MFA-Zwang; gate: `Router::enforceAccountGates()`), `UpdateSignatureVerifier.php`, `UpdateTrustAnchors.php` (signed core update packages, trust anchors / signierte Core-Update-Pakete, Vertrauensanker, 4.2.9), `StoredSecretKeyReport.php` (key IDs of stored secrets for the security audit / Schlüssel-IDs gespeicherter Geheimnisse für das Sicherheits-Audit, 4.3.4)
- `Services/Media/` additions, `MediaReferenceRepairService.php` (4.3.11: references to missing images / Verweise auf fehlende Bilder), `AvifDerivativeService.php`, `AvifRegenerationService.php` (AVIF), `ImageOrientation.php` (EXIF orientation for GD output / EXIF-Ausrichtung für GD-Ausgaben), `ImagePixelLimit.php` (pixel limit before decoding / Pixelgrenze vor dem Dekodieren), `ImageMetadataStripper.php` (`strip_exif` without re-encoding / ohne Neukodierung), `UploadPathRepairService.php` (4.3.6: repair of uploads misplaced in date folders / Reparatur von Uploads in Datumsordnern), `WebpConversionService.php` (4.3.7: bulk WebP conversion in batches / WebP-Massenkonvertierung in Batches), `MediaReferenceRewriter.php` (4.3.7: switches references to the WebP file / stellt Verweise um), `MediaUsageIndex.php`, `MediaUsageRebuildService.php`, `MediaUsageStoreInterface.php`, `DatabaseMediaUsageStore.php`, `MediaPathNormalizer.php`, `MediaReferenceExtractor.php` (interface), `MediaReferenceTitles.php` (optional interface: titles of many items in one query / Titel vieler Inhalte in einer Abfrage) and `Usage/` (`ContentTableReferenceExtractor`, `DownloadReferenceExtractor`, `FormReferenceExtractor`, `HubSiteReferenceExtractor`, `ThemeReferenceExtractor`)
- `Services/Content/`, `ContentStatus.php` (status values incl. `pending`), `ContentWorkflow.php` (four-eyes review, preview links / Vier-Augen-Prinzip, Vorschau-Links), `EditLockService.php` (edit lock and conflict check / Bearbeitungssperre und Konfliktprüfung), `EditVersionGuard.php` (conflict check for other editors / Konfliktprüfung der übrigen Editoren), `ContentLock.php` (save lock per item / Speichersperre je Inhalt), `ChangeSource.php` (source of a change / Quelle einer Änderung), `Drafts/` (working copies of published content / Arbeitsfassungen veröffentlichter Inhalte), `Approval/PublishGate.php` (who may change the published version / wer die öffentliche Fassung ändern darf), `Approval/ApprovalStages.php`, `ApprovalRunService.php`, `ApprovalSubject.php`, `ApprovalFingerprint.php`, `ApprovalSettings.php`, `ApprovalInbox.php`, `ContentReviews.php` (approval stages and the page approvals and tasks, 4.5.1 / Freigabestufen und Arbeitsseite „Freigaben und Aufgaben“), `Notes/` (notes and tasks, 4.5.1 / Notizen und Aufgaben), `CollaborationData.php` (cleanup of notes, approval runs and releases, 4.5.1 / Aufräumen), `Releases/` (publish several items together, 4.5.1 / Release-Pakete), `Access/` (areas of a role, 4.6.1 / Bereiche einer Rolle), `Publication.php` (published and due, 4.6.1 / veröffentlicht und Termin erreicht), `PublicationClock.php` (clears caches at the next date, 4.6.1 / verwirft Zwischenspeicher zum Termin), `PostTags.php` (tags by name / Schlagwörter nach Namen), `LivePreviewService.php` (live preview in the editor / Live-Vorschau im Editor), `ContentExpiryService.php` (expiry and review reminders / Ablauf und Wiedervorlage), `HtmlNestingGuard.php` (linear nesting-depth check before HTML5 parsing / lineare Prüfung der Verschachtelungstiefe vor dem HTML5-Parser)
- `Services/ReusableBlocks/`, `ReusableBlock.php`, `ReusableBlockService.php`, `ReusableBlockMediaExtractor.php` (EditorJS block templates / EditorJS Block Vorlagen)
- `Services/Schema/`, `SchemaV29.php` (indexes and one-time data steps of schema v29, deferred to the database update on large tables / Indizes und Datenübernahmen von Schema v29, 4.3.6), `CallSiteLog.php` (locations reported by the watchers / Fundstellen der Wächter, 4.6.1); `Services/VisitorKey.php` (keyed hash instead of the PHP session ID in statistics tables / Besucherschlüssel statt Sitzungskennung, 4.3.6)
- `Services/Alerts/`, `AlertSchema.php (schema v28 step `capabilities_v28` / einmaliger Schritt von Schema v28, 4.3.0), `AlertService.php` (raise, resolve, acknowledge, flushSuppressed, openAlerts / Alarmdienst mit Entprellung und Mail-Budget), `Alert.php`, `AlertOutcome.php`, `AlertDelivery.php`, `AlertChannel.php` (Kanal-Schnittstelle), `AlertSettings.php` (Cooldowns, Mindestschwere, Budget), `AlertAdmin.php` (logic of the alerts admin page / Logik der Seite *Website-Zustand → Alarme*), `AlertTypes.php` (plugin alert types from `cms_alert_types` / Plugin-Alarmtypen); `Channels/AdminNoticeChannel.php`, `Channels/WebhookChannel.php` (`alert.raised`), `Channels/MailChannel.php` (Zustellwege / Kanäle); `Sources/EventSources.php` (alert sources from cron, backup, offsite, update, schema and webhook hooks / Quellen mit Ereignis); `Sources/AlertCheck.php` (checker interface / Schnittstelle der Prüfer), `Sources/AlertChecks.php` (runs all checkers hourly and for `alerts:check` / Läufer der Prüfer), `Sources/CronStaleCheck.php`, `Sources/BackupStaleCheck.php`, `Sources/MailQueueCheck.php`, `Sources/DiskSpaceCheck.php`, `Sources/SchemaPendingCheck.php`, `Sources/ApprovalOverdueCheck.php` (since 4.5.1, `content.approval_overdue` / seit 4.5.1), `Sources/MembershipRunCheck.php` (since 4.6.2, `membership.run_failed` / seit 4.6.2), `Sources/LockOverdueCheck.php` (since 4.3.3, `ops.lock_overdue:<name>` / seit 4.3.3) (state checkers / Prüfer)
- `Services/Backup/`, `BackupScheduleService.php` (4.4.0: scheduled backups / Zeitplan der Sicherungen), `OffsiteBackupService.php`, `S3Client.php`, `S3Config.php`, `SigV4Signer.php` (S3-compatible offsite backups / S3-kompatible Offsite-Backups)
- `Services/Access/`, access rules for content (4.6.1) / Zugriffsregeln für Inhalte (4.6.1): `ContentAccess.php` (decision, SQL, redaction, blocks / Urteil, SQL, Schwärzen, Blöcke), `AccessDecision.php`, `AccessRule.php`, `AccessRuleRepository.php`, `AccessNotice.php`, `AccessText.php`, `AccessChange.php` (who may loosen / wer lockern darf), `AccessEditor.php` (card in the editors / Karte in den Editoren), `AccessImpact.php` (affected content / betroffene Inhalte), `AccessSummary.php`, `AccessBulk.php`, `AccessRefused.php`, `BlockRules.php` (block rules when writing / Blockregeln beim Schreiben), `AccessPreview.php` (preview as guest or with access / Vorschau als Gast oder mit Zugang), `AccessExchange.php` (export and import / Export und Import), `ContentColumnWatch.php` (themes and plugins that bypass rules / Themes und Plugins, die Regeln umgehen), `Membership.php`, `MembershipTerm.php`, `MembershipClock.php` (start of a membership / Beginn der Mitgliedschaft, 4.6.2), `AccessSchedule.php` (free from day X for Y days / frei ab Tag X für Y Tage, 4.6.2), `MemberContents.php` ("Deine Inhalte" in the member area / im Mitgliederbereich, 4.6.2), `MemberDigest.php` (daily message about newly available content / tägliche Nachricht über neu freie Inhalte, 4.6.2), `TrialService.php`, `PersonKey.php` (trial without payment details, once per person / Testphase ohne Zahlungsmittel, einmal je Person, 4.6.2), `MembershipRuns.php` (last runs for cron status and alert / letzte Läufe für Cron-Status und Alarm, 4.6.2); see / siehe [core/CONTENT-ACCESS.md](core/CONTENT-ACCESS.md)
- `Services/Performance/`: `CriticalCssReducer.php`, `CriticalCssService.php` (4.4.0: critical CSS per theme and template / kritisches CSS je Theme und Vorlage)
- `Services/WebServer/` (4.3.8): `WebServerConfigService.php` (check, repair, backup, live check / Prüfen, Beheben, Sicherung, Live-Prüfung), `HtaccessInspector.php`, `RewriteRuleSet.php`, `WebServerDetector.php`, `HosterCatalog.php`, `directives.php` (Apache directives by context / Apache-Direktiven nach Kontext), `templates/` (`.htaccess`, nginx, Caddy)
- `Services/Webhooks/WebhookService.php`, outbound webhooks / ausgehende Webhooks
- `Services/PublicApi/`, managed API (4.4.0) / verwaltete API (4.4.0): `ApiRegistry.php` (endpoints and schemas / Endpunkte und Schemas), `OpenApiDocument.php`, `ApiController.php` (dispatch and responses / Ablauf und Antworten), `ApiClientService.php` (integrations, secrets, limits / Integrationen, Geheimnisse, Limits), `ApiTokenService.php`, `ApiScopes.php`, `ApiContentSource.php` (visibility rule / Sichtbarkeitsregel), `ApiContentReader.php`, `ApiMediaReader.php`, `ApiClient.php`, `ApiPrincipal.php`, `ApiEndpoint.php`, `ApiParameter.php`, `ApiException.php`
- `Services/Payments/`, `BillingCycle.php`, `PaymentService.php`, `PaymentSettings.php`, `PaymentGatewayInterface.php`, `AbstractGateway.php`, `StripeGateway.php`, `MollieGateway.php`, `UnpaidOrders.php`, `InvoiceService.php`, `InvoicePrivacy.php`, `InvoiceAlerts.php` (4.6.0)
- `Services/Payments/EInvoice/`, e-invoices (4.6.0) / E-Rechnung (4.6.0): `EInvoicePolicy.php` (format / Format), `EInvoiceRules.php` (required data / Pflichtangaben), `EInvoiceProfile.php`, `EInvoiceCustomer.php`, `CountryCodes.php`, `CiiBuilder.php` (XML), `EInvoiceSetup.php` (setup and sample / Einrichtung und Muster); admin views / Ansichten: `admin/views/subscriptions/invoices-einvoice.php`, `invoices-form.php`, `invoices-files.php`
- `Services/FeatureHooks/` additions, `BackupOffsiteHooks`, `ContentExpiryHooks`, `ContentWorkflowHooks`, `ReusableBlockHooks`, `WebhookHooks`, `PublicApiHooks` (managed API: retention and erasure / verwaltete API: Löschfrist und Kontolöschung, 4.4.0), `AlertHooks` (alert webhook event, admin notice and event sources / Webhook-Ereignis, Admin-Hinweis und Quellen der Alarme, 4.3.0), `CommunityHooks` (community listeners, module-gated / Community-Listener, hinter dem Modul-Gate), `PrivacyHooks` (privacy export files on erasure and daily pruning / Datenschutz-Exportdateien bei Löschung und im Tageslauf, 4.3.6), `MemberDigestHooks` (cron and unsubscribe link of the content message / Cron und Abmeldelink der Nachricht über neu freie Inhalte, 4.6.2), `TrialHooks` (daily run and retention rule of trials / Tageslauf und Löschregel der Testphasen, 4.6.2)
- `Services/Newsletter/` additions, `NewsletterConsentLog.php`, `NewsletterMemberService.php`; layouts / Layouts (4.5.1): `NewsletterLayouts.php`, `NewsletterMailLayout.php`, `NewsletterColors.php`; campaigns from posts / Kampagnen aus Beiträgen (4.5.1): `NewsletterDigest.php`, `NewsletterDigestPosts.php`, `NewsletterDigestRenderer.php`
- `Services/Timeline/TimelineBlock.php` (Editor.js block / Block „Zeitleiste“, 4.2.21) and/und `Services/Incident/IncidentBlock.php` (Block „Vorfallsanzeige“, 4.2.23): sanitizer and renderer, registered by / registriert über `FeatureHooks/TimelineHooks` and/und `FeatureHooks/IncidentHooks`
- `Services/Legal/`: `AccessibilityStatementService.php`, `LegalPageLinks.php`, `LegalTextContent.php` (legal texts as Editor.js content / Rechtstexte als Editor.js-Inhalt, 4.2.17)

Admin-Menü und Erweiterungspunkte / Admin menu and extension points:

- `Services/AdminMenu/`, admin sidebar with profiles / Admin-Sidebar mit Profilen: `AdminMenuItem`, `AdminMenuService`, `BadgeProvider`, `CoreCatalog`, `LayoutRepository`, `LayoutValidator`, `MenuBuilder`, `MenuRegistry`, `ProfileLayouts` (see / siehe [admin/ADMIN-MENU.md](admin/ADMIN-MENU.md))
- `Services/FeatureHooks/Registry.php`, `Services/PluginMigration/PluginMigrator.php`, `Services/Retention/RetentionRule.php`, `Services/Retention/PersonKeyRetention.php` (trials of deleted accounts / Testphasen gelöschter Konten, 4.6.2), `Services/EditorJs/EditorJsBlockRegistry.php`, `Services/EditorJs/EditorJsBlockFacts.php` (4.5.0: link targets, addresses and templates in version comparisons / Linkziele, Adressen und Vorlagen im Versionsvergleich), `Services/ContentTypes/ContentTypeRegistry.php` (+ provider interfaces and value objects / Provider-Schnittstellen und Wertobjekte), shared extension points / gemeinsame Erweiterungspunkte

---

## includes

**English** / **Deutsch**

- `includes/functions.php`
- `includes/subscription-helpers.php`
- `includes/functions/admin-menu-profiles.php`
- `includes/functions/admin-menu.php`
- `includes/functions/content-access.php`
- `includes/functions/escaping.php`
- `includes/functions/mail.php`
- `includes/functions/membership.php`
- `includes/functions/options-runtime.php`
- `includes/functions/plugin-public-i18n.php`
- `includes/functions/redirects-auth.php`
- `includes/functions/roles.php`
- `includes/functions/translation.php`
- `includes/functions/wordpress-compat.php`

---

## lang

- `lang/de.yaml`
- `lang/en.yaml`

---

## install

- `install/InstallerController.php`
- `install/InstallerService.php`
- `install/views/admin.php`
- `install/views/blocked.php`
- `install/views/database.php`
- `install/views/layout.php`
- `install/views/site.php`
- `install/views/success.php`
- `install/views/update.php`
- `install/views/welcome.php`

---

## member

- `member/contents.php`
- `member/dashboard.php`
- `member/favorites.php`
- `member/invoices.php`
- `member/media.php`
- `member/messages.php`
- `member/notifications.php`
- `member/plugin-section.php`
- `member/privacy.php`
- `member/profile.php`
- `member/security.php`
- `member/subscription.php`
- `member/includes/bootstrap.php`
- `member/includes/class-member-controller.php`
- `member/partials/alerts.php`
- `member/partials/footer.php`
- `member/partials/header.php`
- `member/partials/plugin-not-found.php`
- `member/partials/sidebar.php`

---

## plugins

**English**

The only installed runtime plugin in this tree is `cms-importer` (15 files).

**Deutsch**

Das einzige installierte Runtime-Plugin in diesem Baum ist `cms-importer` (16 Dateien).

- `plugins/cms-importer/cms-importer.php`
- `plugins/cms-importer/update.json`
- `plugins/cms-importer/admin/log.php`
- `plugins/cms-importer/admin/page.php`
- `plugins/cms-importer/assets/css/importer.css`
- `plugins/cms-importer/assets/js/importer.js`
- `plugins/cms-importer/includes/class-admin.php`
- `plugins/cms-importer/includes/class-importer.php`
- `plugins/cms-importer/includes/class-xml-parser.php`
- `plugins/cms-importer/includes/trait-admin-cleanup.php`
- `plugins/cms-importer/includes/trait-importer-content.php`
- `plugins/cms-importer/includes/trait-importer-preview.php`
- `plugins/cms-importer/includes/trait-importer-reporting.php`
- `plugins/cms-importer/includes/trait-importer-targets.php`
- `plugins/cms-importer/reports/.htaccess`
- `plugins/cms-importer/reports/EXAMPLE_meta-report.md`

---

## themes

**English**

The only installed runtime theme in this tree is `cms-default` (39 files). Top-level files:

**Deutsch**

Das einzige installierte Runtime-Theme in diesem Baum ist `cms-default` (39 Dateien). Dateien auf oberster Ebene:

- `404.php`
- `archive.php`
- `author.php`
- `authors.php`
- `blog-single.php`
- `blog.php`
- `category.php`
- `contact.php`
- `error.php`
- `footer.php`
- `forgot-password.php`
- `functions.php`
- `header.php`
- `home.php`
- `index.php`
- `login.php`
- `page.php`
- `register.php`
- `search.php`
- `sitemap.php`
- `style.css`
- `tag.php`
- `theme.json`
- `update.json`

Subfolders / Unterordner: `admin/` (customizer: `customizer.php`, `customizer/config.php`, `customizer/helpers.php`, `customizer/partials/`), `js/theme.js`, `partials/` (`archive-overview.php`, `blog-grid-cards.php`, `blog-list-cards.php`, `home-landing.php`, `newsletter.php`, `sidebar.php`).

---

## assets

### CSS (`CMS/assets/css/`)

- `a11y-contrast.css`
- `admin-configuration.css`
- `admin-content-notes.css`
- `admin-content-reviews.css`
- `admin-dashboard.css`
- `admin-downloads.css`
- `admin-editorial-calendar.css`
- `admin-feeds.css`
- `admin-forms.css`
- `admin-hub-site-edit.css`
- `admin-hub-template-editor.css`
- `admin-knowledgebase.css`
- `admin-multisites.css`
- `admin-newsletter.css`
- `admin-plugin-assignment.css`
- `admin-plugins.css`
- `admin-editor-tools.css`
- `admin-post-editor.css`
- `admin-shell.css`
- `admin-sidebar-editor.css`
- `admin-site-tables.css`
- `admin-tabler.css`
- `admin.css`
- `captcha.css`
- `cms-cookie-consent.css`
- `cms-cookie-page.css`
- `cms-mfa.css`
- `community.css`
- `downloads.css`
- `content-access.css`
- `content-types.css`
- `editorjs-content.css`
- `editor-ui.css`
- `feeds.css`
- `forms-public.css`
- `hub-sites.css`
- `incidents-editor.css`
- `incidents.css`
- `knowledgebase-public.css`
- `knowledgebase-tooltip.css`
- `member-dashboard.css`
- `member-newsletter.css`
- `newsletter-public.css`
- `timeline-editor.css`
- `site-tables.css`
- `timeline.css`
- `upload-page.css`

### JavaScript (`CMS/assets/js/`)

- `a11y-scroll-regions.js`
- `admin-accessibility.js`
- `admin-ai-assist.js`
- `admin-ai-services.js`
- `admin-batch-runner.js`
- `admin-bulk.js`
- `admin-comments.js`
- `admin-community-structure.js`
- `admin-content-access.js` (example for the schedule in the card "Zugriff" / Beispiel zur Zeitangabe in der Karte „Zugriff“, 4.6.2)
- `admin-content-editor.js`
- `admin-content-exchange.js`
- `admin-cookie-manager.js`
- `admin-custom-fields.js`
- `admin-dashboard.js`
- `admin-data-requests.js`
- `admin-downloads.js`
- `admin-editorial-calendar.js`
- `admin-feeds.js`
- `admin-field-locks.js` (locked fields in the editors, 4.6.1 / gesperrte Felder in den Editoren)
- `admin-font-manager.js`
- `admin-form-builder.js`
- `admin-form-submissions.js`
- `admin-content-notes.js`
- `admin-hub-site-edit.js`
- `admin-hub-sites.js`
- `admin-hub-template-editor.js`
- `admin-icons.js`
- `admin-knowledgebase.js`
- `admin-landing-page.js`
- `admin-legal-sites.js`
- `admin-link-suggestions.js`
- `admin-media-edit.js`
- `admin-media-integrations.js`
- `admin-media-license.js`
- `admin-media-tools.js`
- `admin-matrix-form.js`
- `admin-member-dashboard.js`
- `admin-menu-editor.js`
- `admin-newsletter.js`
- `admin-plugin-assignment.js`
- `admin-plugin-marketplace.js`
- `admin-plugins.js`
- `admin-search-index.js`
- `admin-seo-editor.js`
- `admin-seo-meta.js`
- `admin-seo-redirects.js`
- `admin-settings.js`
- `admin-sidebar-editor.js`
- `admin-site-tables.js`
- `admin-sso-settings.js`
- `admin-subscriptions.js`
- `admin-system-cron.js`
- `admin-theme-explorer.js`
- `admin-theme-marketplace.js`
- `admin-themes.js`
- `admin-trash.js`
- `admin-user-groups.js`
- `admin-users.js`
- `admin.js`
- `cms-analytics.js`
- `cms-csp-runtime.js`
- `cms-embed-consent.js`
- `cms-inline-actions.js`
- `cookieconsent-init.js`
- `downloads.js`
- `editor-init.js`
- `editor-access-rules.js`
- `editor-link-properties.js`
- `feeds.js`
- `field-conditions.js`
- `forms-public.js`
- `incidents.js`
- `knowledgebase-tooltip.js`
- `member-dashboard.js`
- `photoswipe-init.js`
- `site-tables.js`
- `tabler-bootstrap-bridge.js`
- `timeline.js`
- `upload-chunks.js`
- `upload-page.js`
- `web-vitals.js`

ES modules without build step / ES-Module ohne Build-Schritt (since/seit 4.0.0):

- `admin-shell/`: `api.js`, `command-palette.js`, `dom.js`, `drawer.js`, `recent-links.js`, `shell.js`, `sidebar.js`, `site-switcher.js`, `toolbar.js`, `user-menu.js`
- `captcha/`: `captcha.js` (proof-of-work widget of the core captcha service, solves SHA-256 in the browser and hides the arithmetic alternative while it works / Proof-of-Work-Widget des Captcha-Dienstes, löst SHA-256 im Browser und blendet die Rechenaufgabe aus, solange es arbeitet)
- `community/`: `community.js` (reactions, subscription, report, moderation, solution, preview of the forum / Reaktionen, Abo, Melden, Moderation, Lösung, Vorschau), `editor.js` (visual editor with SunEditor in the write form, incl. images of own attachments / visueller Editor im Schreibformular, mit Bildern eigener Anhänge), `md-bridge.js` (HTML → Markdown bridge / Brücke HTML → Markdown), `compose.js` (attachments by file selection, drag & drop and paste, live preview, local and server drafts in the write form / Anhänge per Dateiauswahl, Ziehen und Einfügen, Live-Vorschau, lokale und Server-Entwürfe im Schreibformular)
- `editor-blocks/`: `block-preview.js` (server preview of core blocks / Server-Vorschau der Core-Blöcke), `download-block.js`, `form-block.js`, `video-block.js` (Block „Video“, 4.4.0), `incident-block.js` (Block „Vorfallsanzeige“, loads / lädt `css/incidents-editor.css`), `reusable-block.js` (Block „Vorlagen“), `timeline-block.js` (Block „Zeitleiste“, loads / lädt `css/timeline-editor.css`). Frontend files of both blocks / Frontend-Dateien beider Blöcke: `css/timeline.css` + `js/timeline.js`, `css/incidents.css` + `js/incidents.js`, loaded only on pages that render the block / nur auf Seiten geladen, die den Block ausgeben
- `member/`: `media.js`, `passkey.js`, `uploads.js` (loaded on demand by `member-dashboard.js` / bei Bedarf von `member-dashboard.js` geladen)
- `post-editor/`: `announcer.js`, `autosave.js`, `checklist.js`, `content-draft.js`, `dialog.js`, `edit-guard.js`, `editor.js`, `focus-mode.js`, `live-preview.js`, `page-editor.js`, `revisions.js`, `sponsored.js`

### Bundled library folders | Gebündelte Bibliotheksordner

Present under `CMS/assets/` (not every inner file listed):

`bacon-qr-code`, `Carbon`, `clock`, `commonmark` (league/commonmark 2.11.5 with league/config, dflydev/dot-access-data, nette/schema and nette/utils as one scoped file `commonmark.php`, namespace `CMS\Vendor\…`, since 4.2.0 / als eine gescopte Datei `commonmark.php`, Namensraum `CMS\Vendor\…`, seit 4.2.0), `cron`, `css`, `dasprid-enum`, `doctrine-lexer`, `dompdf`, `dompdf-php-font-lib`, `dompdf-php-svg-lib`, `dompurify`, `editorjs`, `egulias-email-validator`, `event-dispatcher`, `fonts` (Inter, Source Serif 4, JetBrains Mono; since 4.0.0), `htmlpurifier`, `images`, `js`, `ldaprecord`, `mailer`, `masterminds-html5`, `melbahja-seo`, `mime`, `photoswipe`, `php-jwt`, `polyfill-ctype`, `polyfill-intl-idn`, `polyfill-intl-normalizer`, `polyfill-mbstring`, `psr`, `sabberworm-php-css-parser`, `suneditor`, `symfony-contracts`, `tabler`, `tabler-icons`, `tntsearchhelper`, `tntsearchsrc`, `translation`, `twofactorauth`, `webauthn`, `yaml`, `autoload.php`

These folders were **not** found under `CMS/assets/` (older docs mentioned them): `cookieconsent`, `elfinder`, `filepond`, `msgraph`. Removed in 3.4.02 as unused: `gridjs`, `simplepielibrary`, `simplepiesrc`. Init scripts such as `assets/js/cookieconsent-init.js` still exist.

---

## admin

**English**

`CMS/admin/` contains 552 files: PHP entry points, `modules/`, `views/`, `partials/`, `logs/` and `settings-tabs/`.

Module directories: `comments`, `community`, `content`, `content-types`, `custom-fields`, `dashboard`, `downloads`, `feeds`, `forms`, `hub`, `knowledgebase`, `landing`, `newsletter`, `legal`, `media`, `member`, `menus`, `pages`, `plugins`, `posts`, `reusable-blocks`, `security`, `seo`, `settings`, `subscriptions`, `system`, `tables`, `themes`, `toc`, `translations`, `trash`, `users`.

Entry examples that match public admin routes include `index.php`, `pages.php`, `posts.php`, `media.php`, `users.php`, `plugins.php`, `themes.php`, `cms-loginpage.php`, `cms-logs.php`, `ai-services.php`, `ai-content-creator.php`, `ai-seo-creator.php`, plus the other `CMS/admin/*.php` files in that folder. New in 4.0.0: `admin-ui.php` (JSON endpoint of the admin shell), `post-editor-api.php` (JSON endpoint of the post editor) and `plugin-assignment.php` (plugin assignment per site, view `views/settings/plugin-assignment.php`). Also new: `multisites.php` (MultiSites settings area, view `views/settings/multisites.php`), `configuration.php` (tile pages `/admin/configuration[?group=…]`, views `views/configuration/`), `settings-tabs/admin-menu.php` (settings tab "Admin menu" with the sidebar editor, views `views/settings/admin-menu.php` and `views/settings/admin-sidebar-editor.php`), `settings-tabs/feeds.php` (RSS settings controller and view `views/settings/feeds.php`), `partials/sidebar-nav.php` (sidebar list, also used by the preview) and `views/settings/partials-tabs.php` (shared tab bar of the settings areas).

**Deutsch**

`CMS/admin/` enthält 552 Dateien: PHP-Einstiege, `modules/`, `views/`, `partials/`, `logs/` und `settings-tabs/`.

Modulverzeichnisse: `comments`, `community`, `content`, `content-types`, `custom-fields`, `dashboard`, `downloads`, `feeds`, `forms`, `hub`, `knowledgebase`, `landing`, `newsletter`, `legal`, `media`, `member`, `menus`, `pages`, `plugins`, `posts`, `reusable-blocks`, `security`, `seo`, `settings`, `subscriptions`, `system`, `tables`, `themes`, `toc`, `translations`, `trash`, `users`.

Einstiegsbeispiele zu Admin-Routen sind `index.php`, `pages.php`, `posts.php`, `media.php`, `users.php`, `plugins.php`, `themes.php`, `cms-loginpage.php`, `cms-logs.php`, `ai-services.php`, `ai-content-creator.php`, `ai-seo-creator.php` sowie die übrigen `CMS/admin/*.php`-Dateien. Neu in 4.0.0: `admin-ui.php` (JSON-Endpunkt der Admin-Shell), `post-editor-api.php` (JSON-Endpunkt des Beitragseditors) und `plugin-assignment.php` (Plugin-Zuweisung je Site, View `views/settings/plugin-assignment.php`). Ebenfalls neu: `multisites.php` (Einstellungsbereich MultiSites, View `views/settings/multisites.php`), `configuration.php` (Kachelseiten `/admin/configuration[?group=…]`, Views `views/configuration/`), `settings-tabs/admin-menu.php` (Einstellungs-Tab „Admin-Menü“ mit dem Sidebar-Editor, Views `views/settings/admin-menu.php` und `views/settings/admin-sidebar-editor.php`), `settings-tabs/feeds.php` (RSS-Einstellungs-Controller und View `views/settings/feeds.php`), `partials/sidebar-nav.php` (Sidebar-Liste, auch für die Vorschau) und `views/settings/partials-tabs.php` (gemeinsame Tab-Leiste der Einstellungsbereiche).


Weitere Admin-Seiten (Vorlagen, Backup, Webhooks, Zahlungen, SSO) / More admin pages (templates, backup, webhooks, payments, SSO): `reusable-blocks.php` (EditorJS Block Vorlagen, module `modules/reusable-blocks/ReusableBlocksModule.php`, views `views/reusable-blocks/{index,list,edit}.php`), `backup-settings.php` (+ `views/system/backup-settings.php`), `webhooks.php` (+ `views/system/webhooks.php`), `api-integrations.php` (+ `views/system/api-integrations.php`, 4.4.0), `payments.php` (+ `views/subscriptions/payments.php`), settings tab / Einstellungs-Tab `settings-tabs/sso.php` (+ `views/settings/sso.php`); shared partials / gemeinsame Partials `views/partials/content-workflow-form.php`, `content-workflow-panel.php`, `content-expiry-fields.php`, `content-draft.php`, `content-draft-save.php`, `content-draft-revision.php` (4.5.0), `partials/plugin-workspace.php`.

Admin-Seiten der Core-Funktionen / Admin pages of the core features: `forms.php`, `form-submissions.php`, `downloads.php`, `knowledgebase.php`, `newsletter.php`, `editorial-calendar.php` (+ `editorial-calendar-api.php`), `trash.php`, `content-changes.php`, `translations.php`, `search-index.php` (+ `search-index-api.php`), `content-exchange.php` (+ `content-exchange-api.php`), `data-retention.php`, `media-tools.php` (+ `media-tools-api.php`); settings tabs / Einstellungs-Tabs `settings-tabs/admin-menu.php`, `feeds.php`, `security.php`; since/seit 4.1.0 `settings-tabs/sso.php` (view/View `views/settings/sso.php`) `reusable-blocks.php` (EditorJS Block Vorlagen, views/Views `views/reusable-blocks/`) `backup-settings.php` (Backup-Einstellungen) `webhooks.php` (Webhooks) and/und `payments.php` (Zahlungen, view/View `views/subscriptions/payments.php`) and/und `invoices.php` (Rechnungen, view/View `views/subscriptions/invoices.php`).

---

## Other runtime directories | Weitere Runtime-Verzeichnisse

**English**

| Path | Notes |
|---|---|
| `CMS/assets/` | `assets/dompdf/` (no TCPDF tree in this repository) |
| `CMS/licenses/` | licence texts of bundled components not covered by `THIRD-PARTY-NOTICES.md` |
| `CMS/private/` | private storage (`CMS_PRIVATE_PATH`), created at runtime, not versioned |
| `CMS/logs/` | `.htaccess`, `.gitignore`, rotating log files |
| `CMS/backups/` | `.htaccess`, `index.html` |
| `CMS/uploads/` | `.gitkeep`, `.htaccess` (content is installation-specific) |
| `CMS/views/` | additional views: `auth/`, `community/`, `downloads/`, `feeds/`, `knowledgebase/`, `member/`, `newsletter/`, `partials/` |

**Deutsch**

| Pfad | Hinweise |
|---|---|
| `CMS/assets/` | `assets/dompdf/` (kein TCPDF-Baum in diesem Repository) |
| `CMS/licenses/` | Lizenztexte gebündelter Komponenten, ergänzend zu `THIRD-PARTY-NOTICES.md` |
| `CMS/private/` | privater Speicher (`CMS_PRIVATE_PATH`), zur Laufzeit angelegt, nicht versioniert |
| `CMS/logs/` | `.htaccess`, `.gitignore`, rotierende Logdateien |
| `CMS/backups/` | `.htaccess`, `index.html` |
| `CMS/uploads/` | `.gitkeep`, `.htaccess` (Inhalt ist installationsspezifisch) |
| `CMS/views/` | zusätzliche Views: `auth/`, `community/`, `downloads/`, `feeds/`, `knowledgebase/`, `member/`, `newsletter/`, `partials/` |
