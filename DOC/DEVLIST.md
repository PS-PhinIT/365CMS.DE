# 365CMS Projektdokumentation | DEVLIST
> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable | **Update:** 2026-11-23

## Table of contents | Inhaltsverzeichnis

- [0. Platform](#0-platform--abhängigkeiten-plattformen-und-betriebsgrundlagen)
- [1. System picture](#1-system-picture--systembild)
- [2. Repository and runtime](#2-repository-and-runtime--repository--und-laufzeitmodell)
- [3. Bootstrap](#3-bootstrap--betriebsmodi-und-startpfad)
- [4. Configuration](#4-configuration--konfiguration)
- [5. Container](#5-container--dependency-injection)
- [6. Security](#6-security--sicherheitsarchitektur)
- [7. Authentication](#7-authentication--mfa-passkeys-ldap-jwt)
- [8. Database](#8-database--schema-und-migrationen)
- [9. Content and i18n](#9-content-and-i18n--content-modell-und-mehrsprachigkeit)
- [10. Routing](#10-routing)
- [11. Services](#11-services)
- [12. SEO](#12-seo)
- [13. Plugins](#13-plugins)
- [14. Themes](#14-themes)
- [15. Admin](#15-admin)
- [16. Member](#16-member)
- [17. Hooks](#17-hooks)
- [18. Performance](#18-performance)
- [19. Cron](#19-cron)
- [20. Media](#20-media)
- [21. Logging](#21-logging)
- [22. Best practices](#22-best-practices)
- [23–27. Do not regress](#23-27-do-not-regress--nicht-wieder-tun)
- [28. Pitfalls](#28-pitfalls--stolperfallen)
- [29. Checklist](#29-checklist--checkliste-vor-änderungen)
- [30. Closing](#30-closing--abschlussbild)
- [31. Releases and planning](#31-releases-and-planning--releases-und-planung)

Audience: developers, integrators, auditors, operators. Companion docs: [INDEX.md](INDEX.md), [FILELIST.md](FILELIST.md), [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md).

---

## 0. Platform | Abhängigkeiten, Plattformen und Betriebsgrundlagen

**English**

- **PHP 8.4.1+** is enforced (`CMS_MIN_PHP_VERSION` in `CMS/config.php`).
- Database: **MySQL or MariaDB** via PDO (`pdo_mysql`). No version gate in the installer.
- Typical web server: Apache 2.4 with rewrite, or Nginx `try_files` to `index.php`.
- Required extensions (`EnvironmentInfoService`): `pdo_mysql`, `mbstring`, `json`, `openssl`, `ctype`, `fileinfo`, `session`, `dom`.
- Recommended: `gd` or `imagick`, `curl`, `zip`, `intl`, `pdo_sqlite`, `zlib`, `sodium`, OPcache; optional: `exif`, `iconv`, `apcu`, `redis`/`memcached`, `ldap` (see [INSTALLATION.md](INSTALLATION.md#requirements--systemvoraussetzungen)).
- Bundled runtime libraries under `CMS/assets/` include Editor.js, SunEditor, PhotoSwipe, HTMLPurifier, JWT, WebAuthn, mailer, mime, translation, Tabler, TNTSearch, TwoFactorAuth, Carbon, cron, ldaprecord, melbahja-seo, CommonMark (Community).
- Dompdf lives in `CMS/assets/dompdf/`. **TCPDF is not in this repository.**
- Optional integrations: SMTP / OAuth2 mail, Microsoft Graph mail tokens, LDAP, Passkeys / WebAuthn, cron.

**Deutsch**

- **PHP 8.4.1+** wird erzwungen (`CMS_MIN_PHP_VERSION` in `CMS/config.php`).
- Datenbank: **MySQL oder MariaDB** über PDO (`pdo_mysql`). Kein Versionsgate im Installer.
- Typischer Webserver: Apache 2.4 mit Rewrite oder Nginx `try_files` auf `index.php`.
- Pflicht-Erweiterungen (`EnvironmentInfoService`): `pdo_mysql`, `mbstring`, `json`, `openssl`, `ctype`, `fileinfo`, `session`, `dom`.
- Empfohlen: `gd` oder `imagick`, `curl`, `zip`, `intl`, `pdo_sqlite`, `zlib`, `sodium`, OPcache; optional: `exif`, `iconv`, `apcu`, `redis`/`memcached`, `ldap` (siehe [INSTALLATION.md](INSTALLATION.md#requirements--systemvoraussetzungen)).
- Gebündelte Runtime-Bibliotheken unter `CMS/assets/` umfassen Editor.js, SunEditor, PhotoSwipe, HTMLPurifier, JWT, WebAuthn, Mailer, Mime, Translation, Tabler, TNTSearch, TwoFactorAuth, Carbon, Cron, LdapRecord, melbahja-seo, CommonMark (Community).
- Dompdf liegt unter `CMS/assets/dompdf/`. **TCPDF liegt in diesem Repository nicht vor.**
- Optionale Integrationen: SMTP / OAuth2-Mail, Microsoft-Graph-Mail-Tokens, LDAP, Passkeys / WebAuthn, Cron.

---

## 1. System picture | Systembild

**English**

365CMS is a modular PHP CMS with a hard split between core, admin, member area, theme runtime, plugin runtime, services, routing, security, SEO, and operations. The productive runtime boots from `CMS/`.

Treat it as a small application platform, not as “a few PHP files plus a template”.

Every change should answer: Where is the canonical runtime? Which entry or service is the source of truth? Which assets, hooks, or wrappers are attached? Which security or audit boundary is touched? Does the change affect live operation or docs?

**Deutsch**

365CMS ist ein modulbasiertes PHP-CMS mit klarer Trennung zwischen Core, Admin, Member-Bereich, Theme-Laufzeit, Plugin-Laufzeit, Services, Routing, Sicherheit, SEO und Betrieb. Die produktive Laufzeit startet aus `CMS/`.

Es ist eine kleine Anwendungsplattform, kein „ein paar PHP-Dateien plus Template“.

Jede Änderung sollte klären: Wo liegt die kanonische Runtime? Welcher Entry oder Service ist die Wahrheit? Welche Assets, Hooks oder Wrapper hängen dran? Welche Sicherheits- oder Audit-Grenze wird berührt? Betrifft die Änderung Live-Betrieb oder Doku?

---

## 2. Repository and runtime | Repository- und Laufzeitmodell

**English**

Canonical runtime: `365CMS.DE-MAIN/CMS/`.

- Theme source repo `365CMS.DE-THEME` is **not** auto-loaded.
- Plugin source repo `365CMS.DE-PLUGINS` is **not** auto-loaded.
- Live theme path: `CMS/themes/<slug>/`
- Live plugin path: `CMS/plugins/<slug>/`

Layers: configuration → bootstrap/core → services → admin modules → themes → plugins → member & public UI.

This project’s working model is that the repository should match the deployed runtime. A file that exists only in a sibling source repo is not live.

**Deutsch**

Kanonische Runtime: `365CMS.DE-MAIN/CMS/`.

- Theme-Quellrepo `365CMS.DE-THEME` wird **nicht** automatisch geladen.
- Plugin-Quellrepo `365CMS.DE-PLUGINS` wird **nicht** automatisch geladen.
- Live-Theme-Pfad: `CMS/themes/<slug>/`
- Live-Plugin-Pfad: `CMS/plugins/<slug>/`

Schichten: Konfiguration → Bootstrap/Core → Services → Admin-Module → Themes → Plugins → Member- und Public-UI.

Das Arbeitsmodell dieses Projekts ist, dass das Repository der deployten Runtime entsprechen soll. Eine Datei nur im Nachbar-Quellrepo ist nicht live.

---

## 3. Bootstrap | Betriebsmodi und Startpfad

**English**

Entry: `CMS/index.php` → `CMS/config.php` → `CMS/config/app.php` → `CMS\Bootstrap`.

`Bootstrap::detectMode()`:

| Mode | Trigger |
|---|---|
| `cli` | `PHP_SAPI === 'cli'` |
| `api` | URI path starts with `/api/` |
| `admin` | path is `/admin` or starts with `/admin/` |
| `web` | default |

ThemeManager is not loaded in API/CLI mode. `Database` constructs `SchemaManager` and calls `createTables()` (failures are logged, not thrown).

**Deutsch**

Einstieg: `CMS/index.php` → `CMS/config.php` → `CMS/config/app.php` → `CMS\Bootstrap`.

`Bootstrap::detectMode()`:

| Modus | Auslöser |
|---|---|
| `cli` | `PHP_SAPI === 'cli'` |
| `api` | URI-Pfad beginnt mit `/api/` |
| `admin` | Pfad ist `/admin` oder beginnt mit `/admin/` |
| `web` | Standard |

ThemeManager wird im API-/CLI-Modus nicht geladen. `Database` erzeugt `SchemaManager` und ruft `createTables()` auf (Fehler werden geloggt, nicht geworfen).

---

## 4. Configuration | Konfiguration

**English**

`CMS/config.php` is the stub (PHP gate + load). `CMS/config/app.php` is the template/real config.

Config layers that must not be mixed blindly:

1. static constants in `app.php`
2. persisted settings in `cms_settings`
3. request/session/mode
4. theme.json / plugin metadata / module settings

Security and path parameters do not belong in theme UI settings. `SITE_URL` must not use a trailing slash or a subdirectory.

**Deutsch**

`CMS/config.php` ist der Stub (PHP-Gate + Laden). `CMS/config/app.php` ist Template/echte Konfiguration.

Konfigurationsschichten, die nicht blind vermischt werden dürfen:

1. statische Konstanten in `app.php`
2. persistierte Settings in `cms_settings`
3. Request/Session/Modus
4. theme.json / Plugin-Metadaten / Modulsettings

Sicherheits- und Pfadparameter gehören nicht in Theme-UI-Settings. `SITE_URL` darf keinen Trailing Slash und kein Unterverzeichnis haben.

Constants are listed in [INSTALLATION.md](INSTALLATION.md).

---

## 5. Container | Dependency Injection

**English**

`CMS/core/Container.php` is the service container (`bindInstance()`, `singleton()`, aliases such as `db`, `logger`, `cache`, `mail`, `search`, `seo`).

High-relevance core objects: `Database`, `Security`, `Auth`, `Logger`, `AuditLogger`, `Hooks`, `Router`, `PluginManager`, `ThemeManager`, `CacheManager`, `MigrationManager`, `SchemaManager`, `Version`.

Many services are lazy (first access): Purifier, Mail, MailQueue, Search, Image, SEO, ThemeCustomizer, Pdf.

Do not hide remote I/O in constructors. Do not turn views into a service locator.

**Deutsch**

`CMS/core/Container.php` ist der Service-Container (`bindInstance()`, `singleton()`, Aliase wie `db`, `logger`, `cache`, `mail`, `search`, `seo`).

Kernobjekte mit hoher Relevanz: `Database`, `Security`, `Auth`, `Logger`, `AuditLogger`, `Hooks`, `Router`, `PluginManager`, `ThemeManager`, `CacheManager`, `MigrationManager`, `SchemaManager`, `Version`.

Viele Services sind lazy (erster Zugriff): Purifier, Mail, MailQueue, Search, Image, SEO, ThemeCustomizer, Pdf.

Kein Remote-I/O im Konstruktor verstecken. Views nicht zum Service-Locator machen.

---

## 6. Security | Sicherheitsarchitektur

**English**

Defense in depth: CSRF, XSS, SQL injection, session fixation, unsafe theme/plugin bootstrap, login rate limits, security headers, audit logging.

CSRF lives in `CMS/core/Security.php`: per-action tokens, default one-hour validity, one-shot invalidation after success. Nested admin shells that already verified a token must not blindly verify the same token again.

Sessions: `HttpOnly`, `Secure` on HTTPS, `use_strict_mode`, ID regeneration on init.

Passwords: `PASSWORD_BCRYPT`, cost `12`.

Rate limit: session fallback plus DB `login_attempts` (IP + action + window). Defaults `MAX_LOGIN_ATTEMPTS = 5`, `LOGIN_TIMEOUT = 300`.

Headers include `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, `COOP`, `CORP`, HSTS when HTTPS and not debug, CSP (nonce-based; report-only in debug).

SQL: PDO prepared statements only. Table names only from trusted internal context.

Themes: `realpath()` path checks, `functions.php` scan, rollback to `DEFAULT_THEME`.

Plugins: activation checks bootstrap file, dependencies, and dangerous patterns (`eval`, `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, …).

3.5.0 AI path: admin-only, no public AI routes, no automatic publish, provider policy, HTTPS / Ollama egress rules, atomic quotas (`ai_quota_usage`), CSP-compliant admin JS.

**Deutsch**

Defense in Depth: CSRF, XSS, SQL-Injection, Session-Fixation, unsichere Theme-/Plugin-Bootstraps, Login-Rate-Limits, Security-Header, Audit-Logging.

CSRF sitzt in `CMS/core/Security.php`: Token pro Aktion, Standardgültigkeit eine Stunde, One-Shot nach Erfolg. Eingebettete Admin-Shells, die bereits geprüft haben, dürfen denselben Token nicht blind erneut prüfen.

Sessions: `HttpOnly`, `Secure` bei HTTPS, `use_strict_mode`, ID-Regeneration beim Init.

Passwörter: `PASSWORD_BCRYPT`, Cost `12`.

Rate-Limit: Session-Fallback plus DB `login_attempts` (IP + Aktion + Fenster). Standard `MAX_LOGIN_ATTEMPTS = 5`, `LOGIN_TIMEOUT = 300`.

Header u. a. `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, `COOP`, `CORP`, HSTS bei HTTPS und Nicht-Debug, CSP (nonce-basiert; im Debug Report-Only).

SQL: nur PDO Prepared Statements. Tabellennamen nur aus vertrauenswürdigem internem Kontext.

Themes: `realpath()`-Pfadprüfung, Scan von `functions.php`, Rollback auf `DEFAULT_THEME`.

Plugins: Aktivierung prüft Bootstrap-Datei, Abhängigkeiten und gefährliche Muster (`eval`, `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, …).

AI-Pfad 3.5.0: nur Admin, keine Public-AI-Routen, keine automatische Veröffentlichung, Provider-Policy, HTTPS-/Ollama-Egress, atomare Quotas (`ai_quota_usage`), CSP-konformes Admin-JS.

---

## 7. Authentication | MFA, Passkeys, LDAP, JWT

**English**

Core files: `CMS/core/Auth.php`, `CMS/core/Auth/AuthManager.php`, `CMS/core/Totp.php`.

- TOTP: `core/Auth/MFA/TotpAdapter.php`
- Backup codes: `core/Auth/MFA/BackupCodesManager.php`
- Passkeys / WebAuthn: `core/Auth/Passkey/WebAuthnAdapter.php` plus `CMS/assets/webauthn/`
- LDAP: `core/Auth/LDAP/LdapAuthProvider.php` plus `LDAP_*` constants
- JWT API auth: `JwtService`, Bearer login for `/api/*` only with an explicit `JWT_SECRET` of at least 32 characters (the `AUTH_KEY` fallback only signs); tokens via `POST /api/v1/auth/token` and `/api/v1/auth/refresh`; `JWT_TTL` default 3600, `JWT_ISSUER` default `SITE_URL`
- Microsoft Entra ID SSO (4.1.0): `core/Auth/SSO/`, `core/Routing/SsoRouter.php`

Login branding / public auth pages: admin route `/admin/cms-loginpage` (`cms-loginpage.php`) and views under `CMS/views/auth/`. See [admin/themes-design/CMS-LOGINPAGE.md](admin/themes-design/CMS-LOGINPAGE.md).

**Deutsch**

Kern-Dateien: `CMS/core/Auth.php`, `CMS/core/Auth/AuthManager.php`, `CMS/core/Totp.php`.

- TOTP: `core/Auth/MFA/TotpAdapter.php`
- Backup-Codes: `core/Auth/MFA/BackupCodesManager.php`
- Passkeys / WebAuthn: `core/Auth/Passkey/WebAuthnAdapter.php` plus `CMS/assets/webauthn/`
- LDAP: `core/Auth/LDAP/LdapAuthProvider.php` plus `LDAP_*`-Konstanten
- JWT-API-Auth: `JwtService`, Bearer-Anmeldung für `/api/*` nur mit ausdrücklich gesetztem `JWT_SECRET` ab 32 Zeichen (der Rückfall auf `AUTH_KEY` signiert nur); Tokens über `POST /api/v1/auth/token` und `/api/v1/auth/refresh`; `JWT_TTL` Standard 3600, `JWT_ISSUER` Standard `SITE_URL`
- Microsoft Entra ID SSO (4.1.0): `core/Auth/SSO/`, `core/Routing/SsoRouter.php`

Login-Branding / öffentliche Auth-Seiten: Admin-Route `/admin/cms-loginpage` und Views unter `CMS/views/auth/`. Siehe [admin/themes-design/CMS-LOGINPAGE.md](admin/themes-design/CMS-LOGINPAGE.md).

---

## 8. Database | Schema und Migrationen

**English**

- Wrapper: `CMS/core/Database.php` (PDO, singleton, `get_instance()` alias for plugins)
- Prefix: `DB_PREFIX` (default `cms_`)
- Charset: `DB_CHARSET` (default `utf8mb4`)
- Schema create: `SchemaManager` (Schema `v27`, `SCHEMA_VERSION = 'v27'`)
- Incremental: `MigrationManager`, `DatabaseUpdateRunner`

Installer and admin updater show installed vs. target core and schema versions. Schema markers must not be rolled back through the admin updater. Table `ai_quota_usage` belongs to `v22`.

Do not invent generic foreign-key names that collide schema-wide.

Authoritative table docs: [core/DATABASE-SCHEMA.md](core/DATABASE-SCHEMA.md).

**Deutsch**

- Wrapper: `CMS/core/Database.php` (PDO, Singleton, Alias `get_instance()` für Plugins)
- Präfix: `DB_PREFIX` (Standard `cms_`)
- Zeichensatz: `DB_CHARSET` (Standard `utf8mb4`)
- Schema-Anlage: `SchemaManager` (Schema `v27`, `SCHEMA_VERSION = 'v27'`)
- Inkrementell: `MigrationManager`, `DatabaseUpdateRunner`

Installer und Admin-Updater zeigen installierte und Ziel-Versionen. Schema-Marker dürfen über den Admin-Updater nicht zurückgesetzt werden. Tabelle `ai_quota_usage` gehört zu `v22`.

Keine generischen Foreign-Key-Namen, die schemaweit kollidieren.

Maßgeblich: [core/DATABASE-SCHEMA.md](core/DATABASE-SCHEMA.md).

---

## 9. Content and i18n | Content-Modell und Mehrsprachigkeit

**English**

Pages and posts use EditorJS JSON, sanitized server-side and rendered by `EditorJsRenderer` / related services, not raw HTML. Core blocks beyond the standard tools (download, form, templates, timeline, incidents) register sanitizer, renderer and tool script in `EditorJs\EditorJsBlockRegistry`; since 4.2.17 legal texts use the same editor (`Legal\LegalTextContent`).

Language files: `CMS/lang/de.yaml`, `CMS/lang/en.yaml`. `TranslationService` provides fallbacks when Symfony Translation returns unknown keys unchanged.

DE/EN content paths often need to be updated together. Search indexing must listen to the correct hooks or multilingual fields stay stale.

**Deutsch**

Seiten und Beiträge nutzen EditorJS-JSON, serverseitig sanitisiert und gerendert durch `EditorJsRenderer` / verwandte Services, nicht als rohes HTML. Core-Blöcke neben den Standard-Tools (Download, Formular, Vorlagen, Zeitleiste, Vorfallsanzeige) registrieren Sanitizer, Renderer und Tool-Skript in `EditorJs\EditorJsBlockRegistry`; seit 4.2.17 nutzen Rechtstexte denselben Editor (`Legal\LegalTextContent`).

Sprachdateien: `CMS/lang/de.yaml`, `CMS/lang/en.yaml`. `TranslationService` liefert Fallbacks, wenn Symfony Translation unbekannte Keys unverändert zurückgibt.

DE-/EN-Content-Pfade oft gemeinsam aktualisieren. Die Suchindexierung muss an den richtigen Hooks hängen, sonst bleiben mehrsprachige Felder veraltet.

---

## 10. Routing

**English**

Central: `CMS/core/Router.php`.

Specialized routers in `CMS/core/Routing/`:

- `AdminRouter.php`
- `ApiRouter.php`
- `MemberRouter.php`
- `PublicRouter.php` (includes core auth pages)
- `ThemeRouter.php`
- `ThemeArchiveRepository.php`

Pretty URLs depend on Apache rewrite or Nginx `try_files` plus correct `SITE_URL`.

**Deutsch**

Zentrale: `CMS/core/Router.php`.

Spezialisierte Router in `CMS/core/Routing/`:

- `AdminRouter.php`
- `ApiRouter.php`
- `MemberRouter.php`
- `PublicRouter.php` (inkl. Core-Auth-Seiten)
- `ThemeRouter.php`
- `ThemeArchiveRepository.php`

Pretty URLs brauchen Apache-Rewrite oder Nginx-`try_files` plus korrekte `SITE_URL`.

---

## 11. Services

**English**

Domain logic lives in `CMS/core/Services/`. Inventory: [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md). Overview: [core/SERVICES.md](core/SERVICES.md).

Keep constructors free of hidden side effects. One service, one job. Views should not reimplement service contracts.

AI services in 3.5.0 are admin-only: policy, quotas, retry/fallback, health checks, no public routes.

**Deutsch**

Fachlogik liegt in `CMS/core/Services/`. Inventar: [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md). Überblick: [core/SERVICES.md](core/SERVICES.md).

Konstruktoren ohne versteckte Seiteneffekte. Ein Service, eine Aufgabe. Views sollen Service-Verträge nicht neu implementieren.

AI-Services in 3.5.0 sind admin-only: Policy, Quotas, Retry/Fallback, Healthchecks, keine Public-Routen.

---

## 12. SEO

**English**

Services: `SEOService`, `SeoAnalysisService`, `SeoTrendService`, `RedirectService`, `IndexingService`, `SitemapService`, plus `Services/SEO/*` and `Services/Links/*` (broken link checker).

Admin UI: `CMS/admin/seo*.php`, `CMS/admin/modules/seo/`, `CMS/assets/js/admin-seo-*.js`.

Docs: [admin/seo/SEO.md](admin/seo/SEO.md), [admin/seo/REDIRECTS.md](admin/seo/REDIRECTS.md).

Redirect and 404 dialogs share JavaScript, fix the shared script, not only one view.

**Deutsch**

Services: `SEOService`, `SeoAnalysisService`, `SeoTrendService`, `RedirectService`, `IndexingService`, `SitemapService`, plus `Services/SEO/*` and `Services/Links/*` (broken link checker).

Admin-UI: `CMS/admin/seo*.php`, `CMS/admin/modules/seo/`, `CMS/assets/js/admin-seo-*.js`.

Doku: [admin/seo/SEO.md](admin/seo/SEO.md), [admin/seo/REDIRECTS.md](admin/seo/REDIRECTS.md).

Redirect- und 404-Dialoge teilen sich JavaScript, den gemeinsamen Scriptpfad fixen, nicht nur eine View.

---

## 13. Plugins

**English**

`PluginManager` loads `CMS/plugins/<slug>/`. Current runtime plugin: `cms-importer`.

Development guide: [plugins/PLUGIN-DEVELOPMENT.md](plugins/PLUGIN-DEVELOPMENT.md). Marketplace: [plugins/PLUGIN-MARKETPLACE.md](plugins/PLUGIN-MARKETPLACE.md).

Do not unzip packages directly into production without a staging/check path. Class files must guard against double includes (`Cannot redeclare`).

**Deutsch**

`PluginManager` lädt `CMS/plugins/<slug>/`. Aktuelles Runtime-Plugin: `cms-importer`.

Entwicklungsleitfaden: [plugins/PLUGIN-DEVELOPMENT.md](plugins/PLUGIN-DEVELOPMENT.md). Marktplatz: [plugins/PLUGIN-MARKETPLACE.md](plugins/PLUGIN-MARKETPLACE.md).

Pakete nicht ungeprüft direkt nach Produktion entpacken. Klassendateien gegen Doppel-Includes absichern (`Cannot redeclare`).

---

## 14. Themes

**English**

`ThemeManager` uses `CMS/themes/<slug>/` and `DEFAULT_THEME` (`cms-default`). Current runtime theme: `cms-default`.

Path validation via `realpath()`, syntax/security checks, rollback on failure.

Guide: [theme/THEME-DEVELOPMENT.md](theme/THEME-DEVELOPMENT.md).

**Deutsch**

`ThemeManager` nutzt `CMS/themes/<slug>/` und `DEFAULT_THEME` (`cms-default`). Aktuelles Runtime-Theme: `cms-default`.

Pfadvalidierung per `realpath()`, Syntax-/Sicherheitsprüfung, Rollback bei Fehlern.

Leitfaden: [theme/THEME-DEVELOPMENT.md](theme/THEME-DEVELOPMENT.md).

---

## 15. Admin

**English**

HTTP entries in `CMS/admin/*.php`, logic in `modules/`, templates in `views/`, chrome in `partials/`.

Do not nest forms in admin views. Do not put inline event handlers as the primary interaction contract. Keep UI limits aligned with server-side limits. Preserve tab/filter/edit context after errors.

Plugin admin pages without a full layout should receive the shared `page-body` / `container-xl` wrapper (existing panel-integration contract). Numeric menu positions must not collide across plugins.

**Deutsch**

HTTP-Einstiege in `CMS/admin/*.php`, Logik in `modules/`, Templates in `views/`, Rahmen in `partials/`.

Keine verschachtelten Formulare in Admin-Views. Keine Inline-Event-Handler als primären Interaktionsvertrag. UI-Limits und Server-Limits angleichen. Tab-/Filter-/Edit-Kontext nach Fehlern erhalten.

Plugin-Admin-Seiten ohne vollständiges Layout sollen den gemeinsamen `page-body`-/`container-xl`-Wrapper erhalten. Numerische Menüpositionen dürfen sich zwischen Plugins nicht überschreiben.

---

## 16. Member

**English**

Path `/member`. Files under `CMS/member/` (17 files). Controller `member/includes/class-member-controller.php`. Router `MemberRouter`. Service `MemberService`.

Docs: [member/README.md](member/README.md), [member/MEMBER-DASHBOARD.md](member/MEMBER-DASHBOARD.md), [member/MEMBER-ROUTES.md](member/MEMBER-ROUTES.md), [member/MEMBER-SECURITY.md](member/MEMBER-SECURITY.md).

**Deutsch**

Pfad `/member`. Dateien unter `CMS/member/` (17 Dateien). Controller `member/includes/class-member-controller.php`. Router `MemberRouter`. Service `MemberService`.

Doku: [member/README.md](member/README.md), [member/MEMBER-DASHBOARD.md](member/MEMBER-DASHBOARD.md), [member/MEMBER-ROUTES.md](member/MEMBER-ROUTES.md), [member/MEMBER-SECURITY.md](member/MEMBER-SECURITY.md).

---

## 17. Hooks

**English**

`CMS/core/Hooks.php` is the action/filter system. Reference: [core/HOOKS-REFERENCE.md](core/HOOKS-REFERENCE.md).

Search, cache, plugins, and multilingual saves depend on the correct hook. Do not invent a second event name for an existing contract.

**Deutsch**

`CMS/core/Hooks.php` ist das Action-/Filter-System. Referenz: [core/HOOKS-REFERENCE.md](core/HOOKS-REFERENCE.md).

Suche, Cache, Plugins und mehrsprachige Saves hängen am richtigen Hook. Keinen zweiten Event-Namen für einen bestehenden Vertrag erfinden.

---

## 18. Performance

**English**

`CacheManager`, `AssetOptimizerService` (public files under `cache/optimized-assets/`), `OpcacheWarmupService`, `CoreWebVitalsService`, `PerformanceSafetyNetService`. Admin: `CMS/admin/performance*.php`.

**Deutsch**

`CacheManager`, `AssetOptimizerService` (öffentliche Dateien unter `cache/optimized-assets/`), `OpcacheWarmupService`, `CoreWebVitalsService`, `PerformanceSafetyNetService`. Admin: `CMS/admin/performance*.php`.

---

## 19. Cron

**English**

Entry: `CMS/cron.php`. Services: `CronRunnerService`, `CronExpressionAdapter`. Admin JS: `assets/js/admin-system-cron.js`. Cron (or an equivalent runner) is required for queues, monitoring, and scheduled tasks.

**Deutsch**

Einstieg: `CMS/cron.php`. Services: `CronRunnerService`, `CronExpressionAdapter`. Admin-JS: `assets/js/admin-system-cron.js`. Cron (oder ein gleichwertiger Runner) ist für Queues, Monitoring und Zeitaufgaben nötig.

---

## 20. Media

**English**

`MediaService`, `MediaDeliveryService`, `FileUploadService`, `ImageService`, `ContentMediaPlacementService`. Admin: `CMS/admin/media.php`. Member: `CMS/member/media.php`.

Uploads land in `CMS/uploads/`. Executable uploads must stay blocked. Docs: [admin/media/README.md](admin/media/README.md), [admin/media/MEDIA.md](admin/media/MEDIA.md).

**Deutsch**

`MediaService`, `MediaDeliveryService`, `FileUploadService`, `ImageService`, `ContentMediaPlacementService`. Admin: `CMS/admin/media.php`. Member: `CMS/member/media.php`.

Uploads landen in `CMS/uploads/`. Ausführbare Uploads müssen blockiert bleiben. Doku: [admin/media/README.md](admin/media/README.md), [admin/media/MEDIA.md](admin/media/MEDIA.md).

---

## 21. Logging

**English**

`CMS/core/Logger.php` is PSR-3 compatible. Default path: `ABSPATH . 'logs/'` (`LOG_PATH`). There is **no** `var/logs/` in this repository.

Also: `AuditLogger`, admin CMS logs (`cms-logs.php`, `logs-*.php`). Do not leak raw exceptions into JSON, checkout, media, or admin responses.

**Deutsch**

`CMS/core/Logger.php` ist PSR-3-kompatibel. Standardpfad: `ABSPATH . 'logs/'` (`LOG_PATH`). Es gibt **kein** `var/logs/` in diesem Repository.

Außerdem: `AuditLogger`, Admin-CMS-Logs (`cms-logs.php`, `logs-*.php`). Keine rohen Exceptions in JSON-, Checkout-, Media- oder Admin-Antworten leaken.

---

## 22. Best practices

**English**

- Edit the runtime file under `CMS/`, not only a sibling source repo.
- Escape output; prepare SQL; verify CSRF on every state change.
- Hide empty UI sections instead of placeholder noise (project convention).
- Keep plugin CSS prefixed; do not invent generic `.card` / `.button` collisions.
- After CPT-like or route changes, think through rewrites and caches.
- Match `Version.php`, `update.json`, marketplace metadata, and docs on release.

**Deutsch**

- Die Runtime-Datei unter `CMS/` bearbeiten, nicht nur ein Nachbar-Quellrepo.
- Output escapen; SQL preparen; CSRF bei jedem Zustandswechsel prüfen.
- Leere UI-Abschnitte verstecken statt Platzhaltertext.
- Plugin-CSS präfixen; keine generischen `.card`-/`.button`-Kollisionen.
- Nach Route-Änderungen Rewrites und Caches mitdenken.
- Bei Releases `Version.php`, `update.json`, Marktplatz-Metadaten und Doku angleichen.

---

## 23-27. Do not regress | Nicht-wieder-tun

**English**

Keep these regressions dead:

- nested forms in admin views
- absolute foreign hosts inside internal admin posts/redirects
- inline event handlers as the primary contract
- empty arrays silently replacing remote failures
- different limits in view vs module
- raw exceptions in user-facing JSON
- file read/download without realpath/root contract
- plugin/theme unzip without staging
- assuming an asset fix without checking live initialization
- releasing with broken required footer/auth/contact links
- treating a repo change as theoretical when it is FTP-deployed
- colliding plugin menu positions
- `Cannot redeclare` from double-including plugin classes
- public AI routes or auto-publish of AI output
- schema version rollback through the admin updater
- filename sanitizer regex that triggers `Unknown modifier ']'`

**Deutsch**

Diese Regressionen tot halten:

- verschachtelte Formulare in Admin-Views
- absolute Fremd-Hosts in internen Admin-Posts/Redirects
- Inline-Event-Handler als primären Vertrag
- stille Leer-Arrays als Ersatz für Remote-Fehler
- unterschiedliche Limits in View und Modul
- rohe Exceptions in nutzerseitigem JSON
- Dateilesen/Download ohne Realpath-/Root-Vertrag
- Plugin-/Theme-Unzip ohne Staging
- Asset-Fix ohne Prüfung der Live-Initialisierung
- Release mit defekten Pflichtlinks in Footer/Auth/Kontakt
- Repo-Änderung als „nur theoretisch“ behandeln, obwohl sie per FTP ausgeliefert wird
- kollidierende Plugin-Menüpositionen
- `Cannot redeclare` durch doppeltes Includen von Plugin-Klassen
- öffentliche AI-Routen oder Auto-Publish von AI-Output
- Schema-Versions-Rollback über den Admin-Updater
- Dateinamen-Sanitizer-Regex, der `Unknown modifier ']'` auslöst

Known gaps: [`core/STATUS.md`](core/STATUS.md). Changelog: [`../Changelog.md`](../Changelog.md).

---

## 28. Pitfalls | Stolperfallen

**English**

- Theme/plugin source repo ≠ runtime path
- Redirect/404 UI only half-fixed because JS is shared
- Editor.js changed in only one of factory / asset registry / public renderer
- Search hooked to the wrong event
- Home menu path not normalized as root
- Generic foreign-key names
- Live errors that are cache, rewrite, proxy, or data, not code
- Hard bugs sit on **boundaries**: entry↔module, module↔view, view↔asset, save↔follow-up, source↔runtime, docs↔operations

**Deutsch**

- Theme-/Plugin-Quellrepo ≠ Runtime-Pfad
- Redirect-/404-UI nur halb gefixt, weil JS geteilt ist
- Editor.js nur an einer Stelle von Factory / Asset-Registry / Public-Renderer geändert
- Suche am falschen Event
- Home-Menüpfad nicht als Root normalisiert
- generische Foreign-Key-Namen
- Live-Fehler durch Cache, Rewrite, Proxy oder Daten, nicht Code
- Harte Bugs sitzen an **Übergängen**: Entry↔Modul, Modul↔View, View↔Asset, Save↔Folgeprozess, Quelle↔Runtime, Doku↔Betrieb

---

## 29. Checklist | Checkliste vor Änderungen

**English**

Before a non-trivial change:

- [ ] Am I editing the runtime file under `CMS/`?
- [ ] Correct hook, router, shell, or view?
- [ ] DE/EN paths both affected?
- [ ] Shared JS or service involved?
- [ ] CSRF, escape, prepared statements?
- [ ] Settings, cache, index, cron?
- [ ] Theme/plugin runtime contract still true?
- [ ] Extra audit/logging needed?
- [ ] After deploy, which live URL must be checked?

**Deutsch**

Vor einer nicht trivialen Änderung:

- [ ] Bearbeite ich die Runtime-Datei unter `CMS/`?
- [ ] Richtiger Hook, Router, Shell oder View?
- [ ] DE-/EN-Pfade beide betroffen?
- [ ] Gemeinsames JS oder Service involviert?
- [ ] CSRF, Escape, Prepared Statements?
- [ ] Settings, Cache, Index, Cron?
- [ ] Theme-/Plugin-Runtime-Vertrag noch gültig?
- [ ] Zusätzliches Audit/Logging nötig?
- [ ] Nach dem Deploy: welche Live-URL muss geprüft werden?

---

## 30. Closing | Abschlussbild

**English**

Runtime chain:

**Configuration → Bootstrap → Security/Auth → Hooks → Services → Router → Module/Theme/Plugin → Logging/Audit → Operations**

Working model for this project:

**Repo ↔ runtime file under `CMS/` ↔ deploy ↔ live check**

Version source of truth: `CMS/core/Version.php` (`Version::CURRENT`). `CMS/update.json`, the feed `marketplace/core/365cms/update.json` on the marketplace host, the published core feed `RELEASE/PUBLIC/core/365cms/update.json` and the newest `Changelog.md` heading must show the same version. Every PR gets its own version: new `Changelog.md` heading `## [X.Y.Z] - YYYY-MM-DD` in the "Keep a Changelog" format the file uses (newest version first; below it only the subsections that have entries, in this order: `### Hinzugefügt` (Added), `### Geändert` (Changed), `### Veraltet` (Deprecated), `### Entfernt` (Removed), `### Behoben` (Fixed), `### Sicherheit` (Security); no "unreleased" sections or `–` placeholders in the version column; the release package check expects exactly this heading with the date from `CMS/update.json`), `Version::CURRENT`, both `update.json` files and the release packages `RELEASE/PUBLIC/core/365cms/365CMS-X.Y.Z-{update,full}.zip` with `RELEASE/PUBLIC/SHA256SUMS` (unsigned since 4.2.21; until 4.3.3 directly under `RELEASE/`) are updated in the same PR.

**Deutsch**

Runtime-Kette:

**Konfiguration → Bootstrap → Security/Auth → Hooks → Services → Router → Modul/Theme/Plugin → Logging/Audit → Betrieb**

Arbeitsmodell dieses Projekts:

**Repo ↔ Runtime-Datei unter `CMS/` ↔ Deploy ↔ Live-Prüfung**

Versionsquelle: `CMS/core/Version.php` (`Version::CURRENT`). `CMS/update.json`, der Feed `marketplace/core/365cms/update.json` auf dem Marketplace-Host, der veröffentlichte Core-Feed `RELEASE/PUBLIC/core/365cms/update.json` und die oberste Überschrift in `Changelog.md` müssen dieselbe Version zeigen. Jeder PR erhält eine eigene Version: neue Überschrift `## [X.Y.Z] - YYYY-MM-DD` in `Changelog.md` im Format „Keep a Changelog“, das die Datei verwendet (neueste Version oben; darunter nur die Unterabschnitte mit Einträgen, in dieser Reihenfolge: `### Hinzugefügt`, `### Geändert`, `### Veraltet`, `### Entfernt`, `### Behoben`, `### Sicherheit`; keine Abschnitte „Unveröffentlicht“ und keine `–`-Platzhalter in der Versionsspalte; die Prüfung des Release-Pakets erwartet genau diese Überschrift mit dem Datum aus `CMS/update.json`); `Version::CURRENT`, beide `update.json` und die Release-Pakete `RELEASE/PUBLIC/core/365cms/365CMS-X.Y.Z-{update,full}.zip` samt `RELEASE/PUBLIC/SHA256SUMS` (seit 4.2.21 unsigniert; bis 4.3.3 direkt unter `RELEASE/`) werden im selben PR angepasst.

---

## 31. Releases and planning | Releases und Planung

**English**

- **4.1.0** (schema `v26`, 90 tables) is released (2026-11-15) with areas 1–5, including invoices ([DOC_PLAN/v4/4.1-PROGRESS.md](../DOC_PLAN/v4/4.1-PROGRESS.md)).
- **4.2.0: Community module** (schema `v27`, 28 `community_*` tables; 118 definitions total): core module `community` under `core/Services/Community/`, routes under `/forum`, capabilities `community.*`, role `moderator`, Markdown renderer with Purifier profile, local captcha and privacy rules. Implementation: [admin/community/README.md](admin/community/README.md), [member/COMMUNITY.md](member/COMMUNITY.md). Internal planning records remain in [DOC_PLAN/v4.2/](../DOC_PLAN/v4/4.2-README.md).
- **4.2.1 to 4.2.21:** corrections from the audit of 4.2.0 (work package n is version 4.2.n), shipped together with 4.2.21; Editor.js block "Zeitleiste" (timeline). **4.2.22:** legal texts are written into the assigned page and allow all page blocks. **4.2.23:** Editor.js block "Vorfallsanzeige" (incidents). **4.2.24:** documentation only. Schema stays `v27`.
- **4.3.0** (schema `v28`, 119 tables; released 2026-12-14): central console `CMS/cli.php` ([core/CLI.md](core/CLI.md)) with shared locks, preflight and fixed exit codes, and real-time alerting (table `alert_state`, webhook event `alert.raised`, hooks `cms_alert_raised`, `cms_alert_resolved`, filter `cms_alert_types`, page *Monitoring → Alarme*, [admin/system-settings/MONITORING.md](admin/system-settings/MONITORING.md)). Planning records: [DOC_PLAN/v4.3/](../DOC_PLAN/v4/4.3-README.md).
- **4.3.1 to 4.3.5** (schema stays `v28`): **4.3.1 to 4.3.3** corrections from the audit of 4.3.0; **4.3.4** remaining items of the audit of 4.2.0, all bundled libraries under `CMS/assets/`, plugin ZIP upload removed; **4.3.5** link properties in the editor and the "Anzeige" label for sponsored posts. Details per version: [Changelog](../Changelog.md).
- **4.4.0** (schema `v30`, 133 tables; released 2026-12-29): custom fields and content types, further languages, live preview, managed API, backup schedule, broken link checker, form templates, video block, site-wide time zone. Planning records: [DOC_PLAN/v4/](../DOC_PLAN/v4/4.4-README.md).
- **4.4.1** (schema `v30`; released 2026-12-29): media library with focal point, cropping, file replacement and chunked upload, AI suggestions for alternative texts.
- **4.4.2** (schema `v30`; released 2026-12-30): consent mode, structured data from fields, internal link suggestions, translation glossary and XLIFF.
- **4.4.3** (schema `v30`; released 2026-12-30): plugin crash protection with safe mode, file integrity check, known devices and leaked passwords, SBOM and AI assistance for more roles.
- **4.4.4** (schema `v30`; released 2026-12-30): audit fixes: settings, mail delivery, bulk actions, GDPR requests and English member pages.
- **4.4.5** (schema `v30`; released 2026-12-30): performance with large data sets, user groups with many members, privacy and accessibility.
- **4.4.6** (schema `v30`; released 2026-12-30): second large audit with 160 fixes, full backups including private files, colour in the admin area.
- **4.5.0** (schema `v31`, 134 tables; released 2026-12-31): working drafts and approval for published content, command palette (Ctrl+K), defaults for the block editor.
- **4.5.1** (schema `v32`, 141 tables; released 2027-01-01): release packages, multi-stage approval and notes for teams, bulk actions in lists, newsletters from posts, updates keep your own files.
- **4.5.2** (schema `v33`, 144 tables; released 2027-01-01): public upload page with invitations and inbox, download page can be switched off, new page “Cookies and services”.
- **4.5.3** (schema `v34`, 149 tables; released 2027-01-01): images and screenshots for downloads, sync of download categories with public GitHub repositories.
- **4.5.4** (schema `v35`, 154 tables; released 2027-01-02): saved list views, accessibility check in the editor and as a report, read-only view as user with a log.
- **4.6.0** (schema `v36`, 154 tables; released 2027-01-02): e-invoices as ZUGFeRD and XRechnung, business details at checkout, cancel and reissue.
- **4.6.1** (schema `v37`, 158 tables; released 2027-01-02): access rules for content and blocks, editorial areas per role, scheduled pages.
- **4.3.9** (schema `v29`; released 2026-12-28): Performance → Database counts and prunes revisions of posts and pages, optimises only tables with reclaimable space; server load is shown, not rated; rate-limit counter rows are kept for 2 hours.
- **4.3.11** (schema `v29`; released 2026-12-29): `/media-file` serves the existing format of a replaced image, `media:repair-references` and an admin action fix the references, identical log warnings are written once per hour.
- **4.3.10** (schema `v29`; released 2026-12-29): fixes for tables, forms, redirects and asset minifying, faster category and tag archives, limits for public search and confirmation mails, two libraries with security fixes.
- **4.3.8** (schema `v29`; released 2026-12-28): Diagnose → Webserver checks and repairs `.htaccess` files against the Apache directive list, live check over HTTP, rules for nginx, IIS and Caddy, hosting tips; `BrotliCompressionQuality` removed from the shipped `.htaccess`.
- **4.3.7** (schema `v29`; released 2026-12-28): bulk WebP conversion as a resumable job in batches, counter without converted images, reference rewriting limited to the own installation and the exact path.
- **4.3.6** (schema `v29`, 121 tables; released 2026-12-28): all 179 findings of the audit of the 4.3.x line (MFA for passkey accounts, abuse protection under concurrency, archive, search, sitemap and admin-list performance, privacy on account deletion, backups limited to the own table prefix, core updates that keep own files in the CMS root, default theme `cms-default` 1.2.0); schema `v29` adds `spam_blacklist`, `monitoring_trends`, `post_tag_rel.sort_at`, new indexes and one-time data migrations. Planning records: [DOC_PLAN/v4.3.6/](../DOC_PLAN/v4/4.3.6-README.md).
- **Tests:** run locally with the test runner `run-all.php` (all suites, one PHP process each; database suites against MariaDB or MySQL). There is no CI workflow in the repository.
- Contracts for new modules stay as in sections 17 (hooks), 11 (services) and 8 (database): one table definition in `SchemaManager::getSchemaQueries()` used by install, update and runtime check; hooks via `FeatureHooks\Registry`; automated tests in the repository.

**Deutsch**

- **4.1.0** (Schema `v26`, 90 Tabellen) ist veröffentlicht (2026-11-15) mit den Bereichen 1–5 einschließlich Rechnungen ([DOC_PLAN/v4/4.1-PROGRESS.md](../DOC_PLAN/v4/4.1-PROGRESS.md)).
- **4.2.0: Community-Modul** (Schema `v27`, 28 `community_*`-Tabellen; 118 Definitionen gesamt): Core-Modul `community` unter `core/Services/Community/`, Routen unter `/forum`, Capabilities `community.*`, Rolle `moderator`, Markdown-Renderer mit Purifier-Profil, lokales Captcha und Datenschutzregeln. Umsetzung: [admin/community/README.md](admin/community/README.md), [member/COMMUNITY.md](member/COMMUNITY.md). Interne Planungsunterlagen liegen unter [DOC_PLAN/v4.2/](../DOC_PLAN/v4/4.2-README.md).
- **4.2.1 bis 4.2.21:** Korrekturen aus dem Audit von 4.2.0 (Arbeitspaket n ist Version 4.2.n), gemeinsam mit 4.2.21 ausgeliefert; Editor.js-Block „Zeitleiste“. **4.2.22:** Rechtstexte werden in die zugeordnete Seite übernommen und erlauben alle Seiten-Blöcke. **4.2.23:** Editor.js-Block „Vorfallsanzeige“. **4.2.24:** nur Dokumentation. Das Schema bleibt `v27`.
- **4.3.0** (Schema `v28`, 119 Tabellen; veröffentlicht 2026-12-14): zentrale Konsole `CMS/cli.php` ([core/CLI.md](core/CLI.md)) mit gemeinsamen Sperren, Vorprüfung und festen Exitcodes sowie Echtzeit-Alarme (Tabelle `alert_state`, Webhook-Ereignis `alert.raised`, Hooks `cms_alert_raised`, `cms_alert_resolved`, Filter `cms_alert_types`, Seite *Monitoring → Alarme*, [admin/system-settings/MONITORING.md](admin/system-settings/MONITORING.md)). Planungsunterlagen: [DOC_PLAN/v4.3/](../DOC_PLAN/v4/4.3-README.md).
- **4.3.1 bis 4.3.5** (Schema bleibt `v28`): **4.3.1 bis 4.3.3** Korrekturen aus dem Audit von 4.3.0; **4.3.4** Restpunkte aus dem Audit von 4.2.0, alle mitgelieferten Bibliotheken unter `CMS/assets/`, ZIP-Upload für Plugins entfernt; **4.3.5** Link-Eigenschaften im Editor und Kennzeichnung „Anzeige“ für gesponserte Beiträge. Einzelheiten je Version: [Changelog](../Changelog.md).
- **4.4.0** (Schema `v30`, 133 Tabellen; veröffentlicht 2026-12-29): eigene Felder und Inhaltstypen, weitere Sprachen, Live-Vorschau, verwaltete API, Zeitplan für Sicherungen, Broken Link Checker, Formularvorlagen, Block „Video“, Zeitzone für die ganze Website. Planungsunterlagen: [DOC_PLAN/v4/](../DOC_PLAN/v4/4.4-README.md).
- **4.4.1** (Schema `v30`; veröffentlicht 2026-12-29): Mediathek mit Fokuspunkt, Zuschnitt, Ersetzen und Upload in Teilstücken, Alternativtext-Vorschläge per KI.
- **4.4.2** (Schema `v30`; veröffentlicht 2026-12-30): Consent Mode, strukturierte Daten aus Feldern, interne Linkvorschläge, Fachglossar und XLIFF.
- **4.4.3** (Schema `v30`; veröffentlicht 2026-12-30): Fehlerschutz für Plugins mit abgesichertem Modus, Dateiprüfung, bekannte Geräte und geleakte Passwörter, Stückliste und KI-Hilfe für weitere Rollen.
- **4.4.4** (Schema `v30`; veröffentlicht 2026-12-30): Korrekturen aus den Audit-Läufen: Einstellungen, Mailversand, Sammelaktionen, DSGVO-Anträge und englische Mitgliederseiten.
- **4.4.5** (Schema `v30`; veröffentlicht 2026-12-30): Leistung mit großen Datenmengen, Benutzergruppen mit vielen Mitgliedern, Datenschutz und Barrierefreiheit.
- **4.4.6** (Schema `v30`; veröffentlicht 2026-12-30): zweites großes Audit mit 160 Korrekturen, Vollsicherung mit privaten Dateien, Farbe im Adminbereich.
- **4.5.0** (Schema `v31`, 134 Tabellen; veröffentlicht 2026-12-31): Arbeitsfassungen und Freigabe für veröffentlichte Inhalte, Befehlspalette mit Strg+K, Voreinstellungen für den Block-Editor.
- **4.5.1** (Schema `v32`, 141 Tabellen; veröffentlicht 2027-01-01): Release-Pakete, mehrstufige Freigabe und Notizen für Teams, Mehrfachauswahl in Listen, Newsletter aus Beiträgen, Updates lassen eigene Dateien stehen.
- **4.5.2** (Schema `v33`, 144 Tabellen; veröffentlicht 2027-01-01): öffentliche Upload-Seite mit Einladungen und Eingang, Download-Seite abschaltbar, neue Seite „Cookies und Dienste“.
- **4.5.3** (Schema `v34`, 149 Tabellen; veröffentlicht 2027-01-01): eigene Bilder und Screenshots für Downloads, Abgleich von Download-Kategorien mit öffentlichen Repositorys auf GitHub.
- **4.5.4** (Schema `v35`, 154 Tabellen; veröffentlicht 2027-01-02): gespeicherte Listenansichten, Prüfung auf Barrieren im Editor und als Bericht, „Als Benutzer ansehen“ mit Protokoll.
- **4.6.0** (Schema `v36`, 154 Tabellen; veröffentlicht 2027-01-02): E-Rechnungen als ZUGFeRD und XRechnung, Angaben für Unternehmen in der Kasse, „Stornieren und neu ausstellen“.
- **4.6.1** (Schema `v37`, 158 Tabellen; veröffentlicht 2027-01-02): Zugriffsregeln für Inhalte und Blöcke, Bereiche für Rollen in der Redaktion, Termine bei Seiten.
- **4.3.9** (Schema `v29`; veröffentlicht 2026-12-28): Performance → Datenbank-Wartung zählt und bereinigt Revisionen von Beiträgen und Seiten, optimiert nur Tabellen mit rückgewinnbarem Platz; Serverlast wird angezeigt, nicht bewertet; Zählzeilen des Rate-Limits bleiben 2 Stunden.
- **4.3.11** (Schema `v29`; veröffentlicht 2026-12-29): `/media-file` liefert die vorhandene Fassung eines ersetzten Bildes, `media:repair-references` und eine Aktion im Admin stellen die Verweise um, gleiche Warnungen stehen nur einmal je Stunde im Protokoll.
- **4.3.10** (Schema `v29`; veröffentlicht 2026-12-29): Korrekturen an Tabellen, Formularen, Weiterleitungen und Minimierung, schnellere Kategorie- und Schlagwortarchive, Grenzen für öffentliche Suche und Bestätigungsmails, zwei Bibliotheken mit Sicherheitskorrekturen.
- **4.3.8** (Schema `v29`; veröffentlicht 2026-12-28): Diagnose → Webserver prüft und repariert `.htaccess`-Dateien anhand der Direktivenliste von Apache, Live-Prüfung per HTTP, Regeln für nginx, IIS und Caddy, Hoster-Tipps; `BrotliCompressionQuality` aus der mitgelieferten `.htaccess` entfernt.
- **4.3.7** (Schema `v29`; veröffentlicht 2026-12-28): WebP-Massenkonvertierung als fortsetzbarer Auftrag in Batches, Zähler ohne bereits konvertierte Bilder, Umstellen der Verweise nur für die eigene Installation und den genauen Pfad.
- **4.3.6** (Schema `v29`, 121 Tabellen; veröffentlicht 2026-12-28): alle 179 Befunde aus dem Audit der Linie 4.3.x (MFA für Passkey-Konten, Missbrauchsschutz bei gleichzeitigen Anfragen, Leistung von Archiven, Suche, Sitemaps und Admin-Listen, Datenschutz beim Löschen von Konten, Sicherungen nur mit eigenem Tabellenpräfix, Core-Update erhält eigene Dateien im CMS-Verzeichnis, Standard-Theme `cms-default` 1.2.0); Schema `v29` ergänzt `spam_blacklist`, `monitoring_trends`, `post_tag_rel.sort_at`, neue Indizes und einmalige Datenübernahmen. Planungsunterlagen: [DOC_PLAN/v4.3.6/](../DOC_PLAN/v4/4.3.6-README.md).
- **Tests:** lokal mit dem Testlauf `run-all.php` (alle Suiten, je Suite ein eigener PHP-Prozess; Datenbank-Suiten gegen MariaDB oder MySQL). Einen CI-Workflow gibt es im Repository nicht.
- Verträge für neue Module bleiben wie in den Abschnitten 17 (Hooks), 11 (Services) und 8 (Datenbank): eine Tabellendefinition in `SchemaManager::getSchemaQueries()` für Installation, Update und Laufzeitprüfung; Hooks über `FeatureHooks\Registry`; automatisierte Tests im Repository.
