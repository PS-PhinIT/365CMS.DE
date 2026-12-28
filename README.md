<div align="center">

<img src="https://365cms.de/assets/images/LOGO_365CMS-wo_Text-75px.png" alt="365CMS logo" width="75" />

# 365CMS

**Self-hosted PHP CMS for websites, blogs and member portals.**<br>
No framework, no build step, no Composer run on the server.

[![Version](https://img.shields.io/badge/version-4.3.9-2563eb?style=flat-square)](https://github.com/PS-PhinIT/365CMS.DE/releases)
[![PHP](https://img.shields.io/badge/PHP-8.4.1%2B-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/)
[![Database](https://img.shields.io/badge/MySQL%20%7C%20MariaDB-utf8mb4-4479A1?style=flat-square&logo=mysql&logoColor=white)](#requirements)
[![License](https://img.shields.io/badge/license-AGPL--3.0--or--later-orange?style=flat-square)](LICENSE)
[![Website](https://img.shields.io/badge/website-365cms.de-0ea5e9?style=flat-square)](https://365cms.de/)

[Website](https://365cms.de/) · [Documentation](DOC/README.md) · [Quick start](#quick-start) · [Changelog](Changelog.md) · [Deutsch](#deutsch)

</div>

<p align="center">
  <img src="SCREENSHOTS/365CMS-Dashboard_1.png" alt="365CMS admin dashboard" width="100%" />
</p>

| Posts | Block editor | Media library | Site health |
|:---:|:---:|:---:|:---:|
| ![Post list](SCREENSHOTS/365CMS-PostList_1.png) | ![Editing a new post](SCREENSHOTS/365CMS-NewPost_1.png) | ![Media library](SCREENSHOTS/365CMS-Medien_1.png) | ![Site health](SCREENSHOTS/365CMS-Website-Zustand_1.png) |

## Contents

- [What is 365CMS?](#what-is-365cms)
- [Features](#features)
- [Requirements](#requirements)
- [Quick start](#quick-start)
- [Updating](#updating)
- [Documentation](#documentation)
- [Project layout](#project-layout)
- [Themes and plugins](#themes-and-plugins)
- [Contributing and tests](#contributing-and-tests)
- [Reporting security issues](#reporting-security-issues)
- [License](#license)
- [Changelog](#changelog)
- [Deutsch](#deutsch)

## What is 365CMS?

365CMS is a content management system written in plain PHP. It runs on ordinary hosting with PHP and MySQL or MariaDB: upload the `CMS/` folder, open the web installer, done. The admin uses native ES modules, so there is no Node.js toolchain and no bundling step.

It is built for people who run a company site, a technical blog or a member portal and do not want to assemble the basics from a dozen plugins. Forms, newsletter, knowledge base, downloads, feed aggregator and a community forum ship in the core. Security measures such as a strict Content Security Policy, passkeys and per-role MFA are part of the core as well.

Current version: **4.3.9**, released `2026-12-28`. Release 4.3.9 reworks Performance → Database (revisions of posts and pages, optimising only where it pays) and no longer rates the server load; see [README-4.3.9.md](RELEASE/README-4.3.9.md). Release 4.3.8 added Diagnose → Webserver, which checks and repairs `.htaccess` files, provides rules for nginx, IIS and Caddy and shows hosting tips, and removes a directive that made Apache with mod_brotli answer every request with 500. Release 4.3.7 fixed the bulk WebP conversion under Performance → Media (counter, automatic batches with progress, references), without a schema change. Release 4.3.6 implemented all 179 findings of the audit of the 4.3.x line (security, abuse protection, performance of archives, search, sitemaps and admin lists, privacy, backups and core updates, the default theme `cms-default` 1.2.0) with database schema `v29`. Release 4.3.5 added link properties in the editor (URL, title, target and link relation `nofollow`, `sponsored` or `ugc`) and an “Anzeige” (advertisement) label for sponsored posts, and closed the gaps found in the review of 4.3.4, without a schema change. Release 4.3.4 fixed the remaining points of the audit of 4.2.0 and updated and trimmed the bundled libraries, without a schema change. Release 4.3.3 implemented the remaining points of the audit of 4.3.0 that were planned for 4.4 (manual all-clear of alerts, LDAP accounts matched by directory ID, console output of plugins, locks and restore, importer transactions, payments), without a schema change; Release 4.3.2 fixed the low findings and notes of the audit of 4.3.0 (alerts, console and backups, locks, LDAP sign-in, importer), without a schema change. Release 4.3.1 fixed the medium findings of the audit of 4.3.0 (LDAP sign-in, Editor.js uploads by members, scheduled posts, restoring backups, alerts, payments after cancellation), without a schema change. Release 4.3.0 added the command-line console (`cli.php`), shared locks for background jobs and alerts by admin notice, mail and webhook.

## Features

### Content and editor

- Pages and posts in a customised [Editor.js](https://editorjs.io/) editor with more than 30 block types: columns, accordion, code tabs, Mermaid diagrams, tables, galleries, forms, downloads, reusable blocks and more. SunEditor remains available as a legacy option.
- **Timeline** block (Zeitleiste): up to 25 entries with text, image or video, six layouts. See [TIMELINE.md](DOC/admin/pages-posts/TIMELINE.md).
- **Incident** block (Vorfallsanzeige): outages, vulnerabilities with CVE and CVSS, maintenance and updates of a provider, up to 50 incidents per block. Visitors filter by severity, type and status. See [INCIDENTS.md](DOC/admin/pages-posts/INCIDENTS.md).
- Revisions with block diff and restore, a publish checklist (featured image, category, meta description of 120 to 160 characters), four-eyes review with expiring preview links, editorial calendar, scheduled publishing, expiry and review reminders.
- Media library with WebP and AVIF variants delivered as `<picture>`, usage index, author and licence fields, removal of EXIF and GPS data on upload.
- Trash for content, media and portal data; ZIP export and import of content between installations.

### Portal features in the core

| Module | What it does |
|:---|:---|
| Forms | Form builder with 15 field types, spam protection, private file uploads, CSV export |
| Newsletter | Double opt-in, templates, segments, batch sending via cron, one-click unsubscribe (RFC 8058) |
| Knowledge base | Glossary with automatic linking and tooltips in posts and pages, CSV packages |
| Downloads | Versions, delivery from private storage, rate limit per IP, statistics |
| Feed aggregator | RSS sources, OPML import and export, email digests |
| Community | Forum with categories, permission matrix, moderation, reactions, subscriptions, search (optional module, off by default) |
| Member area | `/member` with profile, security settings, private media, messages, notifications, GDPR export |
| Payments | Orders and invoices with Stripe and Mollie |

### Security

- Content Security Policy with per-request nonces and Trusted Types, CSRF tokens per action
- Roles with a capability matrix, login throttling per IP and per account, configurable password policy with history
- TOTP, passkeys (WebAuthn) and MFA enforcement per role
- Sign-in through LDAP / Active Directory or Microsoft Entra ID (OIDC with PKCE)
- Secrets and backups encrypted with libsodium (XChaCha20-Poly1305), private storage outside the web root
- Outbound HTTP with SSRF checks, audit log, built-in security audit page, local captcha without third-party services

### Performance

- No framework bootstrap; anonymous GET requests start a session only when one is needed
- OPcache warmup after deployments
- Block assets load only on pages that use the block
- Search index with stemming for 11 languages; keyset pagination in the forum

### Languages

- German and English content per page and post (own title, slug and text), English routes under `/en/`
- Translation status page; optional AI translation that only creates a preview
- Admin interface in German and English

### Extensibility

- Themes and plugins with action and filter hooks; a WordPress XML importer is included
- Marketplace for plugins and themes; packages come from allowlisted hosts and are checked against SHA-256
- JSON API, outbound webhooks, S3-compatible offsite backups

### Administration

- Sidebar profiles (classic, structured or custom with JSON import and export)
- MultiSites switcher with accent colour, plugin assignment and menus per site. This is presentation only, with no separation of data or rights.
- SEO: XML sitemaps, IndexNow, redirects and 404 monitor, schema.org JSON-LD
- Privacy: consent-gated analytics (GA4, GTM, Matomo, Meta Pixel), cookie manager, retention rules with dry run, GDPR export and erasure, generator for legal texts and the accessibility statement
- Operations: cron runner, mail queue via SMTP or Microsoft Graph, backups, update center
- Console `cli.php` for status checks, database update, backups, cache, mail queue and emergency access, with fixed exit codes and JSON output
- Alerts for failed cron runs, backups and updates, stale mail queue, low disk space and security thresholds, by admin notice, mail and webhook (`alert.raised`)
- Optional AI assistance for admins (translation, drafts, SEO metadata) with provider allowlist and quotas; no public AI routes, nothing is published automatically

## Requirements

| Component | Requirement |
|:---|:---|
| PHP | PHP `8.4.1+`, enforced at startup. Extensions: `pdo_mysql`, `mbstring`, `json`, `openssl`; for some features `curl`, `gd`, `zip`, `fileinfo`, `intl`; `sodium` recommended |
| Database | MySQL or MariaDB via PDO, `utf8mb4`. Recommended: MySQL 8.0+ or MariaDB 10.6+ (the installer does not check the version) |
| Web server | Apache 2.4 with `mod_rewrite`, or Nginx with `try_files` and the rules from [INSTALLATION.md](DOC/INSTALLATION.md) |
| File system | Write access to `config/`, `uploads/`, `cache/`, `logs/`, `backups/`, `private/` |
| Cron | At least hourly |

## Quick start

**1. Get the code.** Clone the repository or download a full package (`365CMS-<version>-full.zip`) from [Releases](https://github.com/PS-PhinIT/365CMS.DE/releases) or [`RELEASE/PUBLIC/core/365cms/`](RELEASE/PUBLIC/core/365cms/).

```bash
git clone https://github.com/PS-PhinIT/365CMS.DE.git
```

**2. Point the web root to `CMS/`**, or upload the contents of `CMS/` to your web root.

**3. Run the installer** at `https://example.com/install.php`. It has six steps: system check, database, site and core modules, admin sidebar profile, administrator account, finish. The installer writes `config/app.php` with generated keys, creates database schema `v29` (121 tables) and locks itself with `config/install.lock`.

**4. Log in** at `/cms-login`, open `/admin`, set up mail delivery and backups, then run the security audit at `/admin/security-audit`.

**5. Add a cron job** as the web server user for mail queue, digests, search index, retention rules and alert checks:

```bash
*/5 * * * * php /path/to/CMS/cron.php --task=all --quiet
```

> [!IMPORTANT]
> Nginx ignores `.htaccess`. Block `config/`, `private/`, `logs/`, `backups/`, `cli.php`, `update-recover.php`, `update.json`, the updater work folders `365cms_upd_*` and `.htaccess.bak-*` backups yourself; the rules are in [INSTALLATION.md](DOC/INSTALLATION.md).

## Updating

**From the admin.** *Admin > Updates* (`/admin/updates`) reads the update manifest `update.json` from 365cms.de, with GitHub as fallback. The updater downloads only from allowlisted hosts, checks the SHA-256 checksum from the manifest and installs only newer versions. `config/`, `uploads/`, `private/`, `backups/`, `logs/` and `cache/` stay untouched. Afterwards run the database update on the same page.

**By hand.** Since 4.3.4 the packages of the current release are in [`RELEASE/PUBLIC/core/365cms/`](RELEASE/PUBLIC/core/365cms/), the same files 365cms.de serves under `/marketplace/core/365cms/`; [`RELEASE/`](RELEASE/) keeps the release notes:

| File | Content |
|:---|:---|
| `RELEASE/PUBLIC/core/365cms/365CMS-<version>-update.zip` | Code only, for existing installations |
| `RELEASE/PUBLIC/core/365cms/365CMS-<version>-full.zip` | Complete package for new installations |
| `RELEASE/PUBLIC/SHA256SUMS` | Checksums of all files in `RELEASE/PUBLIC/` (paths relative to that folder, e.g. `core/365cms/…`) |
| `RELEASE/README-<version>.md` | Release notes and update hints |

```bash
# in RELEASE/PUBLIC/ of a checkout; a single downloaded package is compared with
# sha256 (update package) or full_package_sha256 (full package) in core/365cms/update.json
sha256sum -c --ignore-missing SHA256SUMS

# after copying the new code, in the installation's CMS/ folder, as the web server user
php cli.php schema:status            # show the database status
php cli.php schema:update --backup   # back up the database, then run pending migrations
php cli.php check                    # preflight: PHP, database, disk, locks, backups
```

Packages are not signed at the moment. The updater can verify Ed25519 signatures, but no trust anchor ships, so it checks host, checksum and version. Create a backup before every update. Details: [UPDATES.md](DOC/admin/system-settings/UPDATES.md) and [UPDATE-DEPLOYMENT-WORKFLOW.md](DOC/workflow/UPDATE-DEPLOYMENT-WORKFLOW.md).

## Documentation

| Topic | Where |
|:---|:---|
| Overview and index | [DOC/README.md](DOC/README.md) · [DOC/INDEX.md](DOC/INDEX.md) |
| Installation and server setup | [DOC/INSTALLATION.md](DOC/INSTALLATION.md) |
| Architecture and services | [ARCHITECTURE.md](DOC/core/ARCHITECTURE.md) · [SERVICES.md](DOC/core/SERVICES.md) |
| Database schema and hooks | [DATABASE-SCHEMA.md](DOC/core/DATABASE-SCHEMA.md) · [HOOKS-REFERENCE.md](DOC/core/HOOKS-REFERENCE.md) |
| Security model | [SECURITY.md](DOC/core/SECURITY.md) |
| Admin guide | [GUIDE.md](DOC/admin/GUIDE.md) · [ADMIN-MENU.md](DOC/admin/ADMIN-MENU.md) |
| Plugin and theme development | [PLUGIN-DEVELOPMENT.md](DOC/plugins/PLUGIN-DEVELOPMENT.md) · [THEME-DEVELOPMENT.md](DOC/theme/THEME-DEVELOPMENT.md) |

Most documents contain an English and a German part.

## Project layout

```text
365CMS.DE/
├── CMS/              application, point the web root here
│   ├── admin/        admin pages, modules and views
│   ├── assets/       CSS, ES modules, fonts, bundled libraries
│   ├── config/       configuration template
│   ├── core/         bootstrap, container, routers, services, schema
│   ├── includes/     global helpers
│   ├── install/      web installer
│   ├── lang/         UI translations (de.yaml, en.yaml)
│   ├── member/       member area
│   ├── plugins/      cms-importer
│   └── themes/       cms-default
├── DOC/              documentation
├── DOC_PLAN/         plans, audits, roadmap
├── RELEASE/          release notes; PUBLIC/ holds packages and SHA-256 sums
└── SCREENSHOTS/
```

## Themes and plugins

The core ships with one theme and one plugin:

- `cms-default` (Meridian CMS Default), the default theme
- `cms-importer`, imports WordPress XML exports

To build your own, start with [THEME-DEVELOPMENT.md](DOC/theme/THEME-DEVELOPMENT.md) and [PLUGIN-DEVELOPMENT.md](DOC/plugins/PLUGIN-DEVELOPMENT.md).

## Contributing and tests

Pull requests are welcome. Keep them focused, describe changed behaviour in `DOC/` and in [Changelog.md](Changelog.md), and follow the [Code of Conduct](CODE_OF_CONDUCT.md).

Before you open a pull request, run `php -l` on changed files and the test runner `run-all.php` (96 suites, most of them without a database).

## Reporting security issues

Please do not open public issues for vulnerabilities. Send a private report to **security@365cms.de** with affected version, steps to reproduce and impact. Details and a fallback contact are in [SECURITY.md](.github/SECURITY.md). Security fixes are provided for the latest stable release.

## License

365CMS is licensed under the GNU Affero General Public License v3.0 or later (`AGPL-3.0-or-later`), see [LICENSE](LICENSE). You may use, change and redistribute it, also commercially, as long as you pass on the source under the same licence. If you run a modified version as a website, you must offer its source code to its users (AGPL section 13).

Bundled components keep their own licences (MIT, BSD, ISC, Apache-2.0, LGPL, SIL OFL); `poliander/cron` is GPL-3.0-or-later, which is why the project as a whole uses the AGPL. List and licence texts: [THIRD-PARTY-NOTICES.md](CMS/THIRD-PARTY-NOTICES.md) and `CMS/licenses/`. Versions up to 4.2.0 were published under different terms.

## Changelog

All changes are listed in [Changelog.md](Changelog.md) (German). Release notes per package are in `RELEASE/README-<version>.md`, for example [README-4.3.9.md](RELEASE/README-4.3.9.md).

---

<a name="deutsch"></a>

## Deutsch

**365CMS** ist ein selbst gehostetes CMS in PHP ohne Framework und ohne Build-Schritt, für Firmenwebsites, Fachblogs und Mitgliederportale. Formulare, Newsletter, Knowledgebase, Downloads, Feed-Aggregator und ein Community-Forum gehören zum Core. Aktuell ist Version **4.3.9** vom 28.12.2026 mit überarbeiteter Datenbank-Wartung (Revisionen bereinigen, Optimieren nur bei Bedarf, keine Warnung wegen Serverlast; [README-4.3.9.md](RELEASE/README-4.3.9.md)); 4.3.8 brachte *Diagnose → Webserver* (prüft und repariert `.htaccess`-Dateien, Regeln für nginx, IIS und Caddy, Hoster-Tipps); 4.3.7 korrigierte die WebP-Massenkonvertierung; 4.3.6 behob alle 179 Befunde aus dem Audit der Linie 4.3.x (Sicherheit, Missbrauchsschutz, Leistung von Archiven, Suche, Sitemaps und Admin-Listen, Datenschutz, Sicherungen und Core-Update, Standard-Theme `cms-default` 1.2.0) und Datenbankschema `v29`; 4.3.5 brachte Link-Eigenschaften im Editor, die Kennzeichnung „Anzeige“ für Beiträge und die Restpunkte aus der Nachprüfung von 4.3.4; 4.3.4 brachte die Restpunkte aus dem Audit von 4.2.0 und aktualisierte, bereinigte Bibliotheken; 4.3.3 brachte die restlichen, bisher für 4.4 vorgemerkten Punkte aus dem Audit von 4.3.0; 4.3.2 behob die Befunde „niedrig“, 4.3.1 behob die Befunde „mittel“; 4.3.0 brachte die Konsole `cli.php`, gemeinsame Sperren für Hintergrundaufgaben und Alarme per Admin-Hinweis, Mail und Webhook.

**Auf einen Blick**

- Editor.js mit mehr als 30 Blocktypen, darunter **Zeitleiste** (bis 25 Einträge, sechs Darstellungen) und **Vorfallsanzeige** (Ausfälle, Sicherheitslücken mit CVE und CVSS, Wartungen und Updates eines Anbieters, mit Filter im Frontend)
- Revisionen mit Blockvergleich, Veröffentlichungs-Checkliste, Vier-Augen-Freigabe, Redaktionskalender
- Inhalte auf Deutsch und Englisch je Seite und Beitrag, Oberfläche in beiden Sprachen
- CSP mit Nonces und Trusted Types, Passkeys, TOTP, MFA-Pflicht je Rolle, LDAP und Microsoft Entra ID
- Verschlüsselte Geheimnisse und Backups (libsodium), privater Speicher außerhalb des Webroots
- MultiSites-Umschalter mit Akzentfarbe, Plugin-Zuweisung und Menüs je Site; nur Darstellung, keine Trennung von Daten oder Rechten
- Einwilligungsgesteuerte Analytics, Löschfristen mit Probelauf, DSGVO-Auskunft und -Löschung, Generator für Rechtstexte und Barrierefreiheitserklärung
- Konsole `cli.php` für Status, Datenbank-Update, Sicherungen, Cache, Mail-Warteschlange und Notfallzugang; Alarme bei gescheitertem Cron, Backup oder Update, hängender Mail-Warteschlange, wenig Speicher und Sicherheitsschwellen

**Voraussetzungen:** PHP 8.4.1 oder neuer, MySQL oder MariaDB über PDO (empfohlen MySQL 8.0+ oder MariaDB 10.6+), Apache 2.4 oder Nginx, Cronjob mindestens stündlich.

**Installation:** Webroot auf `CMS/` zeigen lassen, `https://ihre-domain.tld/install.php` aufrufen und die sechs Schritte durchlaufen. Danach unter `/cms-login` anmelden, Mailversand und Backups einrichten und das Sicherheits-Audit ausführen. Cron als Benutzer des Webservers:

```bash
*/5 * * * * php /pfad/zu/CMS/cron.php --task=all --quiet
```

**Update:** Über *Admin > Updates* oder von Hand mit den Paketen aus [`RELEASE/PUBLIC/core/365cms/`](RELEASE/PUBLIC/core/365cms/). Vorher die SHA-256-Prüfsumme prüfen (in `RELEASE/PUBLIC/`: `sha256sum -c --ignore-missing SHA256SUMS`; ein einzeln geladenes Paket mit `sha256` bzw. `full_package_sha256` aus `core/365cms/update.json` vergleichen); nach dem Tausch der Dateien `php cli.php schema:update --backup` ausführen. Die Pakete sind derzeit nicht signiert. Vor jedem Update ein Backup anlegen.

**Dokumentation:** [DOC/README.md](DOC/README.md), Installation in [DOC/INSTALLATION.md](DOC/INSTALLATION.md). Die meisten Dokumente haben einen englischen und einen deutschen Teil.

**Sicherheitslücken** bitte nicht öffentlich melden, sondern vertraulich an **security@365cms.de** (Details in [SECURITY.md](.github/SECURITY.md)).

**Lizenz:** GNU Affero General Public License v3.0 oder später (`AGPL-3.0-or-later`), Volltext in [LICENSE](LICENSE). Wer eine geänderte Fassung als Website betreibt, muss den Nutzern deren Quellcode anbieten. Fremdkomponenten behalten ihre eigene Lizenz, siehe [THIRD-PARTY-NOTICES.md](CMS/THIRD-PARTY-NOTICES.md).

**Changelog:** [Changelog.md](Changelog.md)
