# 365CMS Projektdokumentation | README
> **Stand:** 2026-12-27 | **Version:** 4.3.3 | **Status:** Stable | **Schema:** v28

## English (summary)

This folder is the public documentation of 365CMS; the runtime code lives in [`CMS/`](../CMS/). Current version `4.3.3` (`CMS/core/Version.php`, released 2026-12-27: fixes from the audit of 4.3.0; 4.3.0 added the console `cli.php`, shared locks and alerts), PHP 8.4.1+, MySQL or MariaDB, database schema `v28`. Start with [INSTALLATION.md](INSTALLATION.md) to set up a site, [admin/README.md](admin/README.md) to run it, [theme/LEITFADEN.md](theme/LEITFADEN.md) or [plugins/LEITFADEN.md](plugins/LEITFADEN.md) to extend it and [core/ARCHITECTURE.md](core/ARCHITECTURE.md) to understand the core. [INDEX.md](INDEX.md) lists every document. Most documents contain a short English summary followed by a detailed German section.

## Deutsch

### Wo fange ich an?

| Aufgabe | Einstieg | danach |
|---|---|---|
| 365CMS installieren | [INSTALLATION.md](INSTALLATION.md) | [workflow/UPDATE-DEPLOYMENT-WORKFLOW.md](workflow/UPDATE-DEPLOYMENT-WORKFLOW.md) |
| Update einspielen | [admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md) | [admin/system-settings/BACKUP.md](admin/system-settings/BACKUP.md) |
| Website im Admin betreiben | [admin/README.md](admin/README.md) | [admin/GUIDE.md](admin/GUIDE.md), [admin/ADMIN-MENU.md](admin/ADMIN-MENU.md) |
| Inhalte pflegen (Seiten, Beiträge, Editor.js-Blöcke) | [admin/pages-posts/README.md](admin/pages-posts/README.md) | [workflow/CONTENT-MANAGEMENT-WORKFLOW.md](workflow/CONTENT-MANAGEMENT-WORKFLOW.md) |
| Mitgliederbereich und Community betreuen | [member/README.md](member/README.md) | [member/COMMUNITY.md](member/COMMUNITY.md), [admin/community/README.md](admin/community/README.md) |
| Theme entwickeln | [theme/LEITFADEN.md](theme/LEITFADEN.md) | [theme/THEME-DEVELOPMENT.md](theme/THEME-DEVELOPMENT.md) |
| Plugin entwickeln | [plugins/LEITFADEN.md](plugins/LEITFADEN.md) | [plugins/PLUGIN-DEVELOPMENT.md](plugins/PLUGIN-DEVELOPMENT.md) |
| Den Kern verstehen (Bootstrap, Routing, Services) | [core/ARCHITECTURE.md](core/ARCHITECTURE.md) | [core/README.md](core/README.md), [DEVLIST.md](DEVLIST.md) |
| Hooks, API, Tabellen nachschlagen | [core/HOOKS-REFERENCE.md](core/HOOKS-REFERENCE.md) | [core/API-REFERENCE.md](core/API-REFERENCE.md), [core/DATABASE-SCHEMA.md](core/DATABASE-SCHEMA.md) |
| Sicherheit prüfen | [core/SECURITY.md](core/SECURITY.md) | [member/MEMBER-SECURITY.md](member/MEMBER-SECURITY.md), [admin/security/README.md](admin/security/README.md) |
| KI-Funktionen einrichten | [ai/AI-SERVICES.md](ai/AI-SERVICES.md) | [admin/system-settings/AI-SERVICES.md](admin/system-settings/AI-SERVICES.md) |
| Bibliotheken und Assets prüfen | [assets/README.md](assets/README.md) | [assets/ASSET.md](assets/ASSET.md) |
| Bekannte Lücken und Release-Stand | [core/STATUS.md](core/STATUS.md) | [../Changelog.md](../Changelog.md) |
| Alle Dokumente | [INDEX.md](INDEX.md) | |

### Ordner der Dokumentation

| Ordner | Inhalt | Einstieg |
|---|---|---|
| [`core/`](core/) | Architektur, Bootstrap und Routing, Kernklassen, Services, Hooks, Datenbank, API, Sicherheit, Status | [core/README.md](core/README.md) |
| [`admin/`](admin/) | jede Admin-Seite nach Fachbereich: Inhalte, Medien, Benutzer, Abos, Design, SEO, Performance, Sicherheit, Recht, System, Diagnose, Plugins, Community | [admin/README.md](admin/README.md) |
| [`member/`](member/) | Mitgliederbereich `/member`: Routen, Dashboard, Plugin-Bereiche, Sicherheit, Community für Mitglieder | [member/README.md](member/README.md) |
| [`theme/`](theme/) | Theme-Entwicklung, Templates, JavaScript, Komponenten, Design-System | [theme/README.md](theme/README.md) |
| [`plugins/`](plugins/) | Plugin-Entwicklung, Schnellstart, Marketplace | [plugins/LEITFADEN.md](plugins/LEITFADEN.md) |
| [`ai/`](ai/) | KI-Dienste, Anbieter, Assets | [ai/AI-SERVICES.md](ai/AI-SERVICES.md) |
| [`assets/`](assets/) | gebündelte Bibliotheken unter `CMS/assets/` und `CMS/vendor/dompdf/`, eigene CSS-/JS-Dateien, Editor.js | [assets/README.md](assets/README.md) |
| [`workflow/`](workflow/) | Abläufe über mehrere Bereiche: Inhalte, Medien-Upload, API, Marketplace, Update und Deployment | [INDEX.md](INDEX.md#workflows--abläufe) |

Dateien direkt in `DOC/`:

| Datei | Inhalt |
|---|---|
| [INDEX.md](INDEX.md) | Verzeichnis aller Dokumente |
| [INSTALLATION.md](INSTALLATION.md) | Voraussetzungen, Installer, Konfiguration, Webserver, Update-Pakete |
| [DEVLIST.md](DEVLIST.md) | Entwicklerreferenz: Plattform, Verträge, Stolperfallen |
| [FILELIST.md](FILELIST.md) | Strukturkarte der Runtime unter `CMS/` |
| [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md) | Dateiinventar von `CMS/` mit Zahlen je Bereich |
| [FILESTRUCTUR.md](FILESTRUCTUR.md) | Aufbau des Repositorys und des Dokumentationsbaums |

### Eckdaten

- Version `4.3.3` vom 27.12.2026 mit den Korrekturen aus dem Audit von 4.3.0 (4.3.1: Befunde „mittel“, 4.3.2: Befunde „niedrig“ und Hinweise, 4.3.3: die übrigen Punkte); 4.3.0 brachte Konsole `cli.php`, gemeinsame Sperren und Alarme. Schema `v28` (neue Tabelle `alert_state`), PHP 8.4.1+, MySQL oder MariaDB, Tabellenpräfix `cms_`.
- `CMS/core/Version.php`: `RELEASE_DATE = '2026-12-27'`, `STATUS = 'stable'`; `SchemaManager::SCHEMA_VERSION = 'v28'`.
- Konfiguration: `CMS/config/app.php` (vom Installer erzeugt); `CMS/config.php` ist ein Stub.
- Bootstrap-Modi `cli`, `api`, `admin`, `web`; je Request wird nur die passende Routengruppe geladen.
- Der Adminbereich verlangt die Rolle `admin`, Capabilities steuern die einzelnen Seiten. Seit 4.1.6 lassen sich *Zahlungen*, *Rechnungen*, *EditorJS Block Vorlagen* und *Webhooks* über ihre Capability auch an andere Rollen vergeben.
- Das Community-Modul (Forum) ist im Core enthalten und standardmäßig ausgeschaltet: [admin/community/README.md](admin/community/README.md), [member/COMMUNITY.md](member/COMMUNITY.md).
- Neu in der 4.2-Linie: Editor.js-Blöcke „Zeitleiste“ (4.2.21, [admin/pages-posts/TIMELINE.md](admin/pages-posts/TIMELINE.md)) und „Vorfallsanzeige“ (4.2.23, [admin/pages-posts/INCIDENTS.md](admin/pages-posts/INCIDENTS.md)); Rechtstexte im Block-Editor mit Prüfhaken (4.2.17, 4.2.22, [admin/legal/LEGAL.md](admin/legal/LEGAL.md)); Korrekturen aus dem Audit von 4.2.0 (4.2.1 bis 4.2.20, ausgeliefert mit 4.2.21).
- Update-Pakete liegen seit 4.2.21 unsigniert unter `RELEASE/`; der Updater prüft Host, SHA-256-Prüfsumme und Versionsstand ([INSTALLATION.md](INSTALLATION.md#updates--aktualisieren), [admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md)).

### Hinweise

- **Konfiguration:** `CMS/index.php` lädt `config/app.php` vor `config.php`. Eigene Konstanten deshalb in `config/app.php` pflegen und nach jedem Installer-Lauf prüfen.
- **Wartungsmodus:** Seit 3.4.12 liefert der Router Besuchern HTTP 503; Admins und Login-Routen bleiben erreichbar, seit 4.2.17 auch Impressum, Datenschutzerklärung und Barrierefreiheitserklärung.
- **Release-Änderungen:** [../Changelog.md](../Changelog.md) ist die führende Datei. Der Code in `CMS/` und das Schema in `SchemaManager` haben Vorrang vor älteren Planungsnotizen; nicht angekündigte Folgefunktionen gelten nicht als zugesagt.
- **Offene Punkte:** [core/STATUS.md](core/STATUS.md), Abschnitt „Offene Punkte“.
- **Audits:** Laufzeitprüfung im Admin unter `/admin/security-audit` ([admin/security/SECURITY-AUDIT.md](admin/security/SECURITY-AUDIT.md)). Frühere Versionen und ihre Korrekturen sind historische Einträge, nicht der aktuelle Produktstand.
- **Tests:** Automatisierte Tests sind im Repository versioniert und laufen in der CI; die Dokumentation nennt keine einzelnen Test-Suiten.

### Verwandte Einstiege

- [Dokumentationsindex](INDEX.md)
- [Root-README](../README.md)
- [Projekt-Changelog](../Changelog.md)
