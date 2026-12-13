# 365CMS Projektdokumentation | README
> **Stand:** 2026-12-13 | **Version:** 4.2.23 | **Status:** Stable | **Schema:** v27

## English (summary)

This folder is the public documentation tree for 365CMS; runtime code lives in [`CMS/`](../CMS/). Core version `4.2.23` ([`CMS/core/Version.php`](../CMS/core/Version.php), released 2026-12-13, `stable`), PHP 8.4.1+, schema `v27`. Most documents contain a short English summary followed by a detailed German section.

## Deutsch

### Womit ihr anfangen solltet

| Wenn ihr … | dann startet hier |
|---|---|
| das System neu aufsetzt | [INSTALLATION.md](INSTALLATION.md) |
| ein Update oder Deployment plant | [admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md) |
| die Architektur verstehen wollt | [core/ARCHITECTURE.md](core/ARCHITECTURE.md) |
| den Release-/Qualitätsstand und bekannte Lücken sucht | [core/STATUS.md](core/STATUS.md) |
| das Admin-Panel nutzt | [admin/README.md](admin/README.md) · [admin/GUIDE.md](admin/GUIDE.md) |
| den Mitgliederbereich betreut | [member/README.md](member/README.md) |
| Plugins entwickelt | [plugins/LEITFADEN.md](plugins/LEITFADEN.md) → [plugins/PLUGIN-DEVELOPMENT.md](plugins/PLUGIN-DEVELOPMENT.md) |
| Themes entwickelt | [theme/LEITFADEN.md](theme/LEITFADEN.md) → [theme/THEME-DEVELOPMENT.md](theme/THEME-DEVELOPMENT.md) |
| die API oder eigene Endpunkte nutzt | [core/API-REFERENCE.md](core/API-REFERENCE.md) |
| Hooks sucht | [core/HOOKS-REFERENCE.md](core/HOOKS-REFERENCE.md) |
| Tabellen sucht | [core/DATABASE-SCHEMA.md](core/DATABASE-SCHEMA.md) |
| Sicherheitsmechanismen prüft | [core/SECURITY.md](core/SECURITY.md) · [member/MEMBER-SECURITY.md](member/MEMBER-SECURITY.md) |
| KI-Funktionen konfiguriert | [ai/AI-SERVICES.md](ai/AI-SERVICES.md) · [admin/system-settings/AI-SERVICES.md](admin/system-settings/AI-SERVICES.md) |
| Bibliotheken/Assets prüft | [assets/README.md](assets/README.md) |
| Dateien/Struktur sucht | [FILELIST.md](FILELIST.md) · [FILESTRUCTUR.md](FILESTRUCTUR.md) · [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md) · [DEVLIST.md](DEVLIST.md) |
| alle Dokumente sehen wollt | [INDEX.md](INDEX.md) |

### Eckdaten 4.2.23

- Version `4.2.23` (Release `2026-12-13`), Schema `v27`, PHP `8.4.1+`, Tabellenpräfix `cms_`
- `CMS/core/Version.php`: `CURRENT = '4.2.23'`, `RELEASE_DATE = '2026-12-13'`, `STATUS = 'stable'`; `SchemaManager::SCHEMA_VERSION = 'v27'`
- Das vollständige Community-Modul ist im Core enthalten, standardmäßig deaktiviert; Konfiguration und Betrieb sind unter [admin/community/README.md](admin/community/README.md) und [member/COMMUNITY.md](member/COMMUNITY.md) beschrieben.
- Konfiguration: `CMS/config/app.php` (vom Installer erzeugt); `CMS/config.php` ist nur ein Stub
- Bootstrap-Modi `cli`, `api`, `admin`, `web`; je Request wird nur die passende Routengruppe geladen
- Adminbereich nur für Rolle `admin`; Capabilities steuern die einzelnen Seiten
- Änderungen je Release: [../Changelog.md](../Changelog.md) (führende Datei)

### Dokumentationsbereiche

| Ordner | Inhalt |
|---|---|
| [`core/`](core/) | Architektur, Bootstrap/Routing, Klassen, Services, Hooks, Datenbank, API, Sicherheit, Status |
| [`admin/`](admin/) | Jede Admin-Seite nach Fachbereich (Inhalte, Medien, Benutzer, Abos, Design, SEO, Performance, Sicherheit, Recht, System, Diagnose, Plugins; Seitenleisten-Profile siehe [admin/README.md](admin/README.md) und [admin/ADMIN-MENU.md](admin/ADMIN-MENU.md)) inkl. [MAIL.md](admin/system-settings/MAIL.md), [MODULES.md](admin/system-settings/MODULES.md) und [MULTISITES.md](admin/system-settings/MULTISITES.md) |
| [`member/`](member/) | Mitgliederbereich: Routen, Dashboard, Plugin-Registry, Sicherheit |
| [`theme/`](theme/) | Theme-Entwicklung, Templates, JavaScript, Komponenten, Design-System |
| [`plugins/`](plugins/) | Quick Start, Entwicklerhandbuch, Marketplace |
| [`ai/`](ai/) | AI Services, Provider, Assets |
| [`assets/`](assets/) | Gebündelte Bibliotheken unter `CMS/assets/` und `CMS/vendor/dompdf/` |

### Release- und Prüfstatus

- **4.2.23 / v27** ist veröffentlicht (13.12.2026; 4.2.21 mit den Audit-Korrekturen, 4.2.22 und 4.2.23 am selben Tag, 4.2.0 am 23.11.2026). Der ausgelieferte Stand des Community-Moduls ist in [admin/community/README.md](admin/community/README.md), [member/COMMUNITY.md](member/COMMUNITY.md), [core/DATABASE-SCHEMA.md](core/DATABASE-SCHEMA.md) und [core/HOOKS-REFERENCE.md](core/HOOKS-REFERENCE.md) dokumentiert.
- Frühere Versionen und ihre Korrekturen sind historische Einträge in [../Changelog.md](../Changelog.md) und den datierten Dokumenten unter [audit/](../DOC_PLAN/audit/audits/), nicht der aktuelle Produktstand.
- Nicht angekündigte Folgefunktionen werden nicht als zugesagter Roadmap-Stand geführt.
- Automatisierte Tests sind im Repository versioniert und laufen in der CI; die Dokumentation nennt keine einzelnen Test-Suiten.

### Wichtige Hinweise

- **Konfiguration:** `CMS/index.php` lädt `config/app.php` vor `config.php`. Eigene Konstanten deshalb in `config/app.php` pflegen und nach jedem Installer-Lauf prüfen.
- **Wartungsmodus:** Seit 3.4.12 liefert der Router Besuchern HTTP 503; Admins und Login-Routen bleiben erreichbar.
- **Offene Punkte:** [core/STATUS.md](core/STATUS.md) (Abschnitt „Offene Punkte“).
- **Audits:** Prüfberichte unter [audit/README.md](../DOC_PLAN/audit/README.md); Laufzeit-Sicherheitsprüfungen über `/admin/security-audit` ([admin/security/](admin/security/)).
- **Release-Änderungen:** [../Changelog.md](../Changelog.md) ist die führende Datei; der Codezustand in `CMS/` und das Schema in `SchemaManager` haben Vorrang gegenüber älteren Planungsnotizen.

### Verwandte Einstiege

- [Dokumentationsindex](INDEX.md)
- [Root-README](../README.md)
- [Projekt-Changelog](../Changelog.md)
