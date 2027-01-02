# 365CMS Projektdokumentation | Core: Verzeichnisstruktur

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable

## English (summary)

Layout of `CMS/core/` and its role inside the runtime directory `CMS/`. There are no `public/`, `resources/` or `storage/` directories: the web root is `CMS/` itself, writable runtime data lives in `CMS/cache/`, `CMS/logs/`, `CMS/uploads/`, `CMS/backups/` (or, since 4.0.0, the directory set in `CMS_BACKUP_PATH`) and `CMS/config/`, and third-party libraries are bundled under `CMS/assets/` (since 4.3.4 including Dompdf and its libraries `dompdf/`, `dompdf-php-font-lib/`, `dompdf-php-svg-lib/` and `sabberworm-php-css-parser/`; the former separate vendor directory for Dompdf no longer exists).

## Deutsch

### `CMS/core/`

```text
CMS/core/
├── autoload.php               # PSR-4-Autoloader für Namespace CMS\ (+ Klassenaliase)
├── Bootstrap.php  Container.php  Router.php  Hooks.php  Api.php
├── Database.php  SchemaManager.php  MigrationManager.php  DatabaseUpdateRunner.php
├── Security.php  Auth.php  Totp.php
├── CacheManager.php  Logger.php  AuditLogger.php  Debug.php  Json.php  Slug.php  PlainText.php
├── PageManager.php  TableOfContents.php  ThemeManager.php  PluginManager.php  SubscriptionManager.php
├── VendorRegistry.php  Version.php  WP_Error.php  ConfigCustomConstants.php
├── core-root-entries.json     # Core-Einträge im CMS-Root (Core-Update entfernt nur diese, seit 4.3.6)
├── Auth/
│   ├── AuthManager.php
│   ├── LDAP/LdapAuthProvider.php
│   ├── MFA/TotpAdapter.php, BackupCodesManager.php
│   ├── Passkey/WebAuthnAdapter.php
│   └── SSO/                   # Entra ID: EntraSsoService, EntraIdProvider, EntraSettings, IdentityLinker, OidcFlowState, Store
├── Cli/                       # Konsole cli.php: Application, Command, Input, Output; Commands/ mit den Core-Befehlen (seit 4.3.0)
├── Contracts/                 # CacheInterface, DatabaseInterface, LoggerInterface
├── Http/                      # Client, Request, InlineStyleRewriter, AliasHostRewriter, BulkAction, PublicPageOptimizer, PrefetchRequest, SessionLock
├── Member/                    # PluginDashboardRegistry, MemberI18n, MemberSanitizer
├── Ops/                       # JobLock, Preflight, RunResult, Redactor, OpsContext (Betrieb, seit 4.3.0)
├── Routing/                   # ApiRouter, AdminRouter, MemberRouter, PublicRouter, SsoRouter, PaymentRouter, ThemeRouter, ThemeArchiveRepository, ContentVisibility, ContentGate
└── Services/                  # 92 Fachservices im Wurzelordner, dazu Unterordner (Auswahl):
    ├── AI/ (+ Providers/)      # KI-Dienste
    ├── Alerts/                # Alarmdienst (AlertService, Channels/, Sources/), seit 4.3.0
    ├── Backup/                # Zeitplan (BackupScheduleService) und Offsite-Backups S3: OffsiteBackupService, S3Client, S3Config, SigV4Signer
    ├── Community/             # Kernmodul Community (Forum), seit 4.2.0
    ├── Content/               # ContentStatus, ContentWorkflow (Vier-Augen-Prinzip), ContentExpiryService
    ├── EditorJs/              # Editor.js-Hilfsklassen
    ├── FeatureHooks/          # Registry + je Funktion eine Hooks-Klasse (u. a. Alert, BackupOffsite, Community, ContentExpiry, ContentWorkflow, Incident, PublicApi, ReusableBlock, Timeline, Webhook)
    ├── Incident/              # Editor.js-Block „Vorfallsanzeige“ (IncidentBlock), seit 4.2.23
    ├── Landing/               # Landingpage
    ├── Media/                 # Medienbibliothek, AVIF, Verwendungsindex (+ Usage/)
    ├── Payments/              # Stripe, Mollie, PaymentService, InvoiceService, BillingCycle
    ├── PublicApi/             # Verwaltete API: Integrationen, Tokens, Endpunkte, OpenAPI, seit 4.4.0
    ├── ReusableBlocks/        # EditorJS Block Vorlagen
    ├── SEO/                   # SEO-Ausgabe, Sitemaps, Analytics
    ├── Security/              # PasswordPolicyService, MfaEnforcementService, CaptchaService (+ Captcha/), LoginLockoutService, UpdateSignatureVerifier, UpdateTrustAnchors
    ├── SiteTable/             # Tabellen & Hub-Sites
    ├── Timeline/              # Editor.js-Block „Zeitleiste“ (TimelineBlock), seit 4.2.21
    ├── Video/                 # Editor.js-Block „Video“ (VideoBlock), seit 4.4.0
    ├── Webhooks/              # WebhookService
    └── …                      # Downloads, Exchange, Feed, Forms, Knowledgebase, Legal, Newsletter, Retention, Search, Trash, AdminMenu, ContentTypes, PluginMigration (vollständig: ../CMSFILESTRUCTUR.md)
```

### Einordnung in `CMS/`

| Verzeichnis | Inhalt | beschreibbar |
|---|---|---|
| `core/` | Kernklassen (dieses Dokument) | nein |
| `admin/` | Adminbereich ([../admin/FILESTRUCTURE.md](../admin/FILESTRUCTURE.md)) | nein |
| `member/` | Mitgliederbereich ([../member/README.md](../member/README.md)) | nein |
| `includes/` | globale Hilfsfunktionen | nein |
| `themes/` | Themes (`cms-default`) | durch Theme-Installation |
| `plugins/` | Plugins (`cms-importer`) | durch Plugin-Installation |
| `assets/` | gebündelte Bibliotheken, CSS/JS, Bilder; seit 4.3.4 auch Dompdf mit `dompdf/`, `dompdf-php-font-lib/`, `dompdf-php-svg-lib/` und `sabberworm-php-css-parser/` (das frühere eigene Vendor-Verzeichnis für Dompdf gibt es nicht mehr) | durch Updates |
| `lang/` | `de.yaml`, `en.yaml` | nein |
| `install/` | Installer-Klassen und -Views | nein (nach Installation entfernen/sperren) |
| `marketplace/` | nur auf dem Marketplace-Host (365cms.de): Feeds und Pakete (`core/365cms/update.json`, `plugins/index.json`, `themes/index.json`); nicht im Repository, Core-Updates lassen es unangetastet. Die veröffentlichten Feeds liegen im Repository unter `RELEASE/PUBLIC/` | **ja** (nur Marketplace-Host) |
| `views/auth/` | Templates der CMS-eigenen Auth-Seiten (`CmsAuthPageService`) | nein |
| `config/` | `app.php`, `media-settings.json`, `media-meta.json` | **ja** |
| `cache/` | Dateicache, Schema-Flag, Sperrdateien unter `locks/` (seit 4.3.0, verlegbar mit `CMS_LOCK_PATH`) | **ja** |
| `logs/` | Kanal-Logs, `error.log` | **ja** |
| `uploads/` | Medien, Mitglieder-Uploads, Schriften | **ja** |
| `private/` | privater Dateispeicher (`PrivateStorageService`), wenn `CMS_PRIVATE_PATH` nicht gesetzt ist: geschützte Downloads, Formular-Uploads, Community-Anhänge, Import/Export | **ja** |
| `backups/` | Backups (Standard, per `CMS_BACKUP_PATH` außerhalb des Webroots ablegbar), Performance-Snapshots (bleiben immer hier) | **ja** |

### Namespaces und Autoloading

| Namespace | Pfad | Loader |
|---|---|---|
| `CMS\` | `CMS/core/` | `core/autoload.php` |
| `CMS\Services\…`, `CMS\Routing\…`, `CMS\Auth\…` | Unterordner von `core/` | `core/autoload.php` |
| Vendor-Namespaces (`Symfony\…`, `HTMLPurifier`, `LdapRecord\…`, `Carbon\…`, `TeamTNT\TNTSearch\…`, `Melbahja\Seo\…` …) | `CMS/assets/<paket>/` | `assets/autoload.php` (über `VendorRegistry`) |
| `Dompdf\` | `CMS/assets/dompdf/` | `assets/autoload.php` (über `VendorRegistry`) |

Die Admin-Module (`CMS/admin/modules/…`) sind globale Klassen ohne Namespace und werden von ihren Einstiegsdateien per `require` geladen.

### Verwandte Dokumente

[CORE-CLASSES.md](CORE-CLASSES.md) · [../CMSFILESTRUCTUR.md](../CMSFILESTRUCTUR.md) · [../FILESTRUCTUR.md](../FILESTRUCTUR.md)
