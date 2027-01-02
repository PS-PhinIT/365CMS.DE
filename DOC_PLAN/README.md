# 365CMS Planungs- und Workflow-Dokumentation

> **Stand:** 2027-01-02 | **Aktueller Produktstand:** siehe [STATUS.md](STATUS.md)

`DOC_PLAN/` bündelt operative Workflows, verbindliche Architekturentscheidungen und historische
Umsetzungspläne. `DOC/workflow` existiert nicht mehr und darf weder als Ablage noch als Linkziel
verwendet werden.

## Zentrale Navigation

1. [STATUS.md](STATUS.md) – verbindliche Gesamtübersicht und einzige Liste der aktuell offenen Punkte
2. [Roadmap Inhaltsplattform](ROADMAP-CONTENT-PLATFORM.md) – Freigabe-Workflow, eigene Felder/Typen und weitere Sprachen
3. [Release 4.1](v4/4.1-README.md) – ausgelieferte Bereiche 1–5 und der nach 4.3.0 verschobene Bereich 6
4. [Release 4.2: Community](v4/4.2-README.md) – ausgeliefertes Community-Modul, P2/P3- und Abnahmerest
5. [Release 4.2.x](v4/4.2-README.md) – Patches und P1-Abnahmereste
6. [Release 4.3](v4/4.3-README.md) – CLI und Alerting
7. [Release 4.3.5](v4/4.3.5-README.md) – Link-Eigenschaften im Editor und Kennzeichnung „Anzeige“ (ausgeliefert 27.12.2026)
8. [Release 4.4](v4/4.4-README.md) – Custom Fields/Typen, N Sprachen, Live Preview, Managed API und die Ergänzungen vom 29.12.2026
9. [Releases 4.5 bis 4.9](v4/4.5-ROADMAP.md) – schrittweiser Ausbau bis 5.0; Spezifikation für [4.5](v4/4.5-README.md) und [4.6](v4/4.6-README.md)
10. [Release 5.0](v5/README.md) – visueller Seiten-Baukasten; dazu die Funktionsliste aus dem Vergleich mit anderen CMS und Plugins
11. [Releases 6.x](v6/README.md) – Erweiterungen mit begrenzten Rechten, KI-Agenten, Medienarchiv, Portale
12. [Zwischenaudit](ZWISCHENAUDIT.md) – feste Prüfläufe vor jeder Version ab 4.4

## Operative Workflows

| Dokument | Zweck |
|---|---|
| [API-Integration](../DOC/workflow/API-INTEGRATION-WORKFLOW.md) | Core-API verwenden und eigene Plugin-Endpunkte bereitstellen |
| [Content Management](../DOC/workflow/CONTENT-MANAGEMENT-WORKFLOW.md) | Seiten und Beiträge anlegen, prüfen, planen und veröffentlichen |
| [Medien-Upload](../DOC/workflow/MEDIA-UPLOAD-WORKFLOW.md) | Uploadwege, Validierung, Nachverarbeitung und Auslieferung |
| [Marketplace](../DOC/workflow/MARKETPLACE-WORKFLOW.md) | Plugins/Themes installieren oder veröffentlichen |
| [Update und Deployment](../DOC/workflow/UPDATE-DEPLOYMENT-WORKFLOW.md) | Backup, Core-/Datenbank-Update, Deployment und Rollback |

## Übergreifende Spezifikationen

| Dokument | Bedeutung |
|---|---|
| [Admin-Menü-Profile](ADMIN-MENU-PROFILE.md) | Umgesetzte Menüstruktur für Classic, Structured und Custom |
| [Verbindliche Klarstellungen](KLARSTELLUNGEN.md) | Historische, weiterhin geltende Architekturentscheidungen |
| [Plugin-Parität](PLUGIN-PARITY.md) | Nachweis der 4.0.0-Core-Integration ehemals separater Plugins |
| [Inhaltsplattform](ROADMAP-CONTENT-PLATFORM.md) | Ausgelieferter Freigabe-Ablauf und offene Teile B/C |

## Versionen

### 4.1.0

- ✅ Identität, Konto-Sicherheit und SSO
- ✅ Medien- und Nutzungsindex
- ✅ Redaktions-Workflow, Blockvorlagen und Inhaltsablauf
- ✅ Offsite-Backups und Webhooks
- ✅ Zahlungen und Rechnungen
- ✅ CLI und Echtzeit-Alerting, ausgeliefert mit 4.3.0

Details und Liefernachweise: [v4/4.1-PROGRESS.md](v4/4.1-PROGRESS.md)

### 4.2.0

- ✅ Community-Kernmodul, Moderation, Suche, Profile, Benachrichtigungen und Schema v27
- 🟡 Community P2/P3 und externe Abnahmepunkte

Details und Restumfang: Community-Roadmap, archiviert (mit 7070b4eaf entfernt): `git show 7070b4eaf^:DOC_PLAN/v4.2/ROADMAP.md`; Übersicht: [v4/4.2-README.md](v4/4.2-README.md)

### 4.3.0

- ✅ Konsole `cli.php` und Echtzeit-Alerting (Admin-Hinweis, Mail, Webhook `alert.raised`), Schema v28 – ausgeliefert 14.12.2026
- ✅ gemeinsamer Preflight-/Worker-Betriebsvertrag (Sperren, Vorprüfung, Laufergebnis) – ausgeliefert
- ✅ übernommene 4.2.x-Reste (WXR-Import in Schritten, Zahlungen, Webhook-Ziel, PDF-Umbruch, LDAP-Anmeldung, `community:recount`) – ausgeliefert

Details: [v4/4.3-README.md](v4/4.3-README.md), Umsetzung: [v4/4.3-IMPLEMENTATION-PLAN.md](v4/4.3-IMPLEMENTATION-PLAN.md)

### 4.4.0

- 🟡 Custom Fields und eigene Inhaltstypen (umgesetzt, nicht veröffentlicht)
- 🔴 normalisiertes Modell für beliebig viele Sprachen
- 🔴 Live-Splitscreen-Vorschau
- 🔴 Managed Public API mit Client Credentials/API-Keys und OpenAPI
- 🔴 Ergänzungen: Performance, Backups, Formulare, Feldtypen, Tabellen, Video, Broken Link Checker

Details: [v4/4.4-README.md](v4/4.4-README.md)

## Pflegehinweise

- Statusänderungen zuerst in [STATUS.md](STATUS.md) eintragen, danach die betroffene Detaildatei.
- Ausgelieferte Versionen bleiben als historische Baseline erhalten.
- Je Hauptversion gibt es genau einen Ordner (`v4/`, `v5/`, `v6/`) ohne Unterordner. Dateinamen beginnen mit der Version:
  `v4/4.4-ROADMAP.md`, `v4/4.3.6-AUDIT.md`, Nachweise als `v4/4.2-NACHWEIS-…`. Übergreifende Dokumente liegen direkt in `DOC_PLAN/`.
- Keine Pfade oder Verweise auf `DOC/workflow` wieder einführen.
