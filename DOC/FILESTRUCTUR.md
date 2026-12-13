# 365CMS Projektdokumentation | FILESTRUCTUR
> **Stand:** 2026-12-13 | **Version:** 4.2.24 | **Status:** Stable | **Schema:** v27

## Table of contents | Inhaltsverzeichnis

- [Purpose](#purpose--zweck)
- [Repository root](#repository-root--repository-wurzel)
- [Documentation tree](#documentation-tree--dokumentationsbaum)
- [Related workspace repositories](#related-workspace-repositories--benachbarte-workspace-repositories)
- [How to read this file](#how-to-read-this-file--lesehilfe)

---

## Purpose | Zweck

**English**

This document describes the **repository layout** of `365CMS.DE-MAIN`. It is not the CMS runtime inventory.

| Document | Role |
|---|---|
| [FILESTRUCTUR.md](FILESTRUCTUR.md) | this file: repository and documentation layout |
| [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md) | inventory of the `CMS/` runtime |
| [FILELIST.md](FILELIST.md) | developer-oriented structure map |
| [DEVLIST.md](DEVLIST.md) | technical reference |

**Deutsch**

Dieses Dokument beschreibt die **Repository-Struktur** von `365CMS.DE-MAIN`. Es ist kein Inventar der CMS-Runtime.

| Dokument | Rolle |
|---|---|
| [FILESTRUCTUR.md](FILESTRUCTUR.md) | diese Datei: Repository- und Dokumentationslayout |
| [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md) | Inventar der Runtime `CMS/` |
| [FILELIST.md](FILELIST.md) | entwicklerfreundliche Strukturkarte |
| [DEVLIST.md](DEVLIST.md) | technische Referenz |

---

## Repository root | Repository-Wurzel

**English**

Verified top-level entries of this repository:

| Path | Type | Purpose |
|---|---|---|
| `CMS/` | directory | **productive runtime** (web root in typical deployments) |
| `DOC/` | directory | public project documentation |
| `RELEASE/` | directory | release packages per version: `365CMS-<version>-update.zip`, `-full.zip`, `-update.json`, `-SHA256SUMS.txt` and `README-<version>.md` (packages unsigned since 4.2.21; the 4.2.0 packages remain as baseline for upgrade checks); `tools/sign-update.php` creates keys, signs and verifies packages (since 4.2.9); `PUBLIC/` holds the upload for `https://365cms.de/marketplace/` (core, public plugins and themes in marketplace format), built by `tools/build-public.php` |
| `DOC_PLAN/` | directory | internal, versioned planning documents and audit reports (`DOC_PLAN/audit/`); not part of the published documentation |
| `SCREENSHOTS/` | directory | screenshots |
| `.github/` | directory | `CODEOWNERS`, `SECURITY`, `dependabot.yml`, `workflows/security.yml`, `deps/` (dependency manifests for the scans) |
| `.gitattributes` | file | git attributes |
| `LICENSE` | file | licence (AGPL-3.0-or-later); third-party licences in `CMS/THIRD-PARTY-NOTICES.md` |
| `README.md` | file | public project README |
| `Changelog.md` | file | project changelog |
| `CODE_OF_CONDUCT.md` | file | code of conduct |
| `.gitignore` | file | git ignore rules |

`ASSETS/` (asset staging), `AUDIT/` and `tools/` are referenced in older notes and in `VendorRegistry` (staging paths) but are **not** part of this repository; they exist only in local maintainer workspaces. The automated tests are versioned in the repository and run in CI; they are not part of the release packages.

There is **no** `var/` directory in this repository. Application logs are configured as `CMS/logs/` (`LOG_PATH` in `config/app.php`).

**Deutsch**

Verifizierte Top-Level-Einträge dieses Repositories:

| Pfad | Typ | Zweck |
|---|---|---|
| `CMS/` | Verzeichnis | **produktive Runtime** (in typischen Deployments das Webroot) |
| `DOC/` | Verzeichnis | öffentliche Projektdokumentation |
| `RELEASE/` | Verzeichnis | Release-Pakete je Version: `365CMS-<Version>-update.zip`, `-full.zip`, `-update.json`, `-SHA256SUMS.txt` und `README-<Version>.md` (seit 4.2.21 unsigniert; die Pakete 4.2.0 bleiben als Ausgangsstand für Upgrade-Prüfungen); `tools/sign-update.php` erzeugt Schlüssel, signiert und prüft Pakete (seit 4.2.9); `PUBLIC/` enthält den Upload für `https://365cms.de/marketplace/` (Core, öffentliche Plugins und Themes im Marketplace-Format), gebaut mit `tools/build-public.php` |
| `DOC_PLAN/` | Verzeichnis | interne, versionierte Planungsunterlagen und Prüfberichte (`DOC_PLAN/audit/`); nicht Teil der veröffentlichten Dokumentation |
| `SCREENSHOTS/` | Verzeichnis | Screenshots |
| `.github/` | Verzeichnis | `CODEOWNERS`, `SECURITY`, `dependabot.yml`, `workflows/security.yml`, `deps/` (Abhängigkeitsmanifeste für die Scans) |
| `.gitattributes` | Datei | Git-Attribute |
| `LICENSE` | Datei | Lizenz (AGPL-3.0-or-later); Fremdlizenzen in `CMS/THIRD-PARTY-NOTICES.md` |
| `README.md` | Datei | öffentliches Projekt-README |
| `Changelog.md` | Datei | Projekt-Changelog |
| `CODE_OF_CONDUCT.md` | Datei | Verhaltenskodex |
| `.gitignore` | Datei | Git-Ignore-Regeln |

`ASSETS/` (Asset-Staging), `AUDIT/` und `tools/` werden in älteren Notizen und in `VendorRegistry` (Staging-Pfade) erwähnt, sind aber **nicht** Teil dieses Repositories. Die automatisierten Tests sind im Repository versioniert und laufen in der CI; sie gehören nicht zu den Release-Paketen und werden in der Dokumentation nicht einzeln genannt.

Es gibt **kein** Verzeichnis `var/` in diesem Repository. Anwendungslogs sind als `CMS/logs/` konfiguriert (`LOG_PATH` in `config/app.php`).

---

## Documentation tree | Dokumentationsbaum

**English**

Canonical files directly under `DOC/`:

| File | Purpose |
|---|---|
| [README.md](README.md) | documentation overview |
| [INDEX.md](INDEX.md) | documentation index |
| [INSTALLATION.md](INSTALLATION.md) | installation |
| [DEVLIST.md](DEVLIST.md) | developer reference |
| [FILELIST.md](FILELIST.md) | runtime structure map |
| [FILESTRUCTUR.md](FILESTRUCTUR.md) | repository layout (this file) |
| [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md) | CMS runtime inventory |

Subfolders (all present):

| Folder | Purpose |
|---|---|
| `DOC/admin/` | admin documentation |
| `DOC/ai/` | AI concept docs |
| `DOC/assets/` | asset / vendor docs (`ASSET.md` and area READMEs live **here**) |
| `DOC/core/` | core documentation |
| `DOC/member/` | member documentation |
| `DOC/plugins/` | plugin documentation |
| `DOC/theme/` | theme documentation |
| `DOC/workflow/` | cross-area procedures (content, media upload, API, marketplace, update and deployment) |

Audit plans, protocols and reports are in `DOC_PLAN/audit/`, outside the public documentation tree. [INDEX.md](INDEX.md) lists every document under `DOC/`.

Broken historical links (do **not** use):

- `DOC/ASSET.md`, actual path is `DOC/assets/ASSET.md`
- `AUDIT/`, not present in this repository
- `DOC/_cms_inventory_current.txt`, file does not exist

**Deutsch**

Kanonische Dateien direkt unter `DOC/`:

| Datei | Zweck |
|---|---|
| [README.md](README.md) | Dokumentationsüberblick |
| [INDEX.md](INDEX.md) | Dokumentationsindex |
| [INSTALLATION.md](INSTALLATION.md) | Installation |
| [DEVLIST.md](DEVLIST.md) | Entwicklerreferenz |
| [FILELIST.md](FILELIST.md) | Runtime-Strukturkarte |
| [FILESTRUCTUR.md](FILESTRUCTUR.md) | Repository-Layout (diese Datei) |
| [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md) | CMS-Runtime-Inventar |

Unterordner (alle vorhanden):

| Ordner | Zweck |
|---|---|
| `DOC/admin/` | Admin-Dokumentation |
| `DOC/ai/` | AI-Konzeptdokumente |
| `DOC/assets/` | Asset-/Vendor-Dokumente (`ASSET.md` und Bereichs-READMEs liegen **hier**) |
| `DOC/core/` | Core-Dokumentation |
| `DOC/member/` | Member-Dokumentation |
| `DOC/plugins/` | Plugin-Dokumentation |
| `DOC/theme/` | Theme-Dokumentation |
| `DOC/workflow/` | bereichsübergreifende Abläufe (Inhalte, Medien-Upload, API, Marketplace, Update und Deployment) |

Audit-Pläne, -Protokolle und -Berichte liegen unter `DOC_PLAN/audit/`, außerhalb der öffentlichen Dokumentation. [INDEX.md](INDEX.md) führt jedes Dokument unter `DOC/`.

Historisch kaputte Links (nicht verwenden):

- `DOC/ASSET.md`, tatsächlicher Pfad: `DOC/assets/ASSET.md`
- `AUDIT/`, in diesem Repository nicht vorhanden
- `DOC/_cms_inventory_current.txt`, Datei existiert nicht

---

## Related workspace repositories | Benachbarte Workspace-Repositories

**English**

On this machine, sibling folders next to `365CMS.DE-MAIN` include:

- `365CMS.DE-THEME`, theme source repository
- `365CMS.DE-PLUGINS`, plugin source repository

The running CMS loads themes and plugins **only** from:

- `365CMS.DE-MAIN/CMS/themes/`
- `365CMS.DE-MAIN/CMS/plugins/`

A change in a sibling repo is not live until it is present under those runtime paths.

**Deutsch**

Auf dieser Maschine liegen neben `365CMS.DE-MAIN` unter anderem:

- `365CMS.DE-THEME`. Theme-Quellrepository
- `365CMS.DE-PLUGINS`. Plugin-Quellrepository

Das laufende CMS lädt Themes und Plugins **nur** aus:

- `365CMS.DE-MAIN/CMS/themes/`
- `365CMS.DE-MAIN/CMS/plugins/`

Eine Änderung in einem Nachbar-Repo ist nicht live, solange sie nicht unter diesen Runtime-Pfaden liegt.

---

## How to read this file | Lesehilfe

**English**

- Working on **runtime behaviour** → start in `CMS/` and [FILELIST.md](FILELIST.md)
- Working on **repository orientation** → this file
- Working on **exact CMS file inventory** → [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md)
- Working on **architecture and contracts** → [DEVLIST.md](DEVLIST.md)

**Deutsch**

- Arbeit an **Runtime-Verhalten** → in `CMS/` und [FILELIST.md](FILELIST.md) beginnen
- Arbeit an **Repository-Orientierung** → diese Datei
- Arbeit am **CMS-Dateiinventar** → [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md)
- Arbeit an **Architektur und Verträgen** → [DEVLIST.md](DEVLIST.md)
