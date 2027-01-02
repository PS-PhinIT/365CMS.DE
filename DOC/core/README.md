# 365CMS Projektdokumentation | Core: Übersicht

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Schema:** v38 | **Status:** Stable

## English (summary)

This folder documents the runtime core in `CMS/core/`: bootstrap and request lifecycle, routing, classes and services, database schema, hooks, JSON API, security model, directory structure and the current implementation status. All statements were verified against the source code on 2026-10-02 and rechecked for 4.2.24 on 2026-12-13.

## Deutsch

### Dokumente

| Dokument | Inhalt |
|---|---|
| [ARCHITECTURE.md](ARCHITECTURE.md) | Schichten, Einstiegspunkte, Laufzeitmodi, Bootstrap, Routing/Dispatch, Mehrsprachigkeit |
| [CORE-CLASSES.md](CORE-CLASSES.md) | alle Kernklassen mit Aufgaben und Methoden |
| [SERVICES.md](SERVICES.md) | Service-Schicht, Container-Aliase, Konventionen |
| [CONTENT-TYPE-PROVIDERS.md](CONTENT-TYPE-PROVIDERS.md) | Inhaltstyp-Provider für Papierkorb, Export/Import und Suchindex |
| [CONTENT-ACCESS.md](CONTENT-ACCESS.md) | Zugriffsregeln für Inhalte: Dienst, Ausgabewege, Filter |
| [DATABASE-SCHEMA.md](DATABASE-SCHEMA.md) | Datenbankschicht, Migrationen, alle Tabellen |
| [HOOKS-REFERENCE.md](HOOKS-REFERENCE.md) | sämtliche Actions und Filter mit Argumenten |
| [API-REFERENCE.md](API-REFERENCE.md) | JSON-Endpunkte, Parameter, Fehlercodes |
| [SECURITY.md](SECURITY.md) | Header, CSP, Sessions, Authentifizierung, CSRF, Datenhaltung |
| [STRUCTURE.md](STRUCTURE.md) | Verzeichnisse, Namespaces, Autoloading |
| [CLI.md](CLI.md) | Konsole `cli.php` (seit 4.3.0): Aufruf, Optionen, Exitcodes, JSON-Ausgabe, Audit |
| [STATUS.md](STATUS.md) | Versionsstand, Änderungen seit 3.4.00, bekannte Lücken |

### Kernfakten

- `CMS\Version::CURRENT = '4.6.1'`, Schema `v38`, PHP ≥ 8.4.1.
- Einstieg `CMS/index.php` → `CMS\Bootstrap` → Modus `cli`/`api`/`admin`/`web` → `CMS\Router`.
- Routing nach Präfix: `/api` → `ApiRouter`, `/admin` → `AdminRouter`, `/member`/`/dashboard` → `MemberRouter`, Rest → `PublicRouter` + `ThemeRouter`.
- Erweiterung über `CMS\Hooks`, Plugins (`CMS/plugins/`) und Themes (`CMS/themes/`).
- Datenbank über `CMS\Database` (PDO, Prepared Statements), Präfix `cms_`.

### Lesepfade

- **Neu im Projekt:** ARCHITECTURE → STRUCTURE → CORE-CLASSES.
- **Plugin-Entwicklung:** HOOKS-REFERENCE → SERVICES → [../plugins/PLUGIN-DEVELOPMENT.md](../plugins/PLUGIN-DEVELOPMENT.md).
- **Betrieb/Sicherheit:** SECURITY → STATUS → [../admin/security/README.md](../admin/security/README.md).
