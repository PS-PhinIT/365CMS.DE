# 365CMS – Projektdokumentation | Abschnitt: Release-Pakete 4.2.23

## English

This release directory documents the distributable `4.2.23` packages (release date 2026-12-13, database schema `v27`, unchanged since 4.2.0). Both packages contain deployable code only; installation-specific runtime data is never part of a package.

4.2.23 is a feature release on top of 4.2.22 (see `README-4.2.22.md` for the legal-text fixes and `README-4.2.21.md` for the audit fixes of 4.2.1 to 4.2.20 and the timeline block):

- **Editor.js block "Vorfallsanzeige" (incident timeline):** next to the timeline block, posts and pages get a timeline for incidents at a provider: outages, degradations, security incidents, vulnerabilities, data breaches, maintenance, updates/patches and announcements, in the cloud, on-premises or hybrid. Each incident (up to 50 per block) has a name, start and end (date with optional time; no end means "ongoing"), computed duration, time zone CET/CEST or UTC, severity, status, affected services, regions, provider reference, impact, cause according to the vendor, authority with its assessment, workaround, CVE IDs linked to cve.org, CVSS score with rating and vector, "actively exploited", "fixed in", up to 6 links and a history of up to 20 status updates. Layouts: timeline, compact and cards; visitors can filter by severity, type, status and "open incidents only". Documentation: `DOC/admin/pages-posts/INCIDENTS.md`.

**Update notes:** no schema change. The package is not signed; the SHA-256 checksum is verified. The block appears in the editor's block picker under *Layout & Spezial → Vorfallsanzeige* after the update; reload open editor tabs.

Contents: `365CMS-4.2.23-update.zip`, `365CMS-4.2.23-full.zip`, `365CMS-4.2.23-update.json`, `365CMS-4.2.23-SHA256SUMS.txt`.

## Deutsch

Dieses Verzeichnis dokumentiert die auslieferbaren Pakete `4.2.23` (Release 13.12.2026, Datenbankschema `v27`, unverändert seit 4.2.0). Update- und Vollpaket enthalten ausschließlich auslieferbaren Code; installationsspezifische Laufzeitdaten gehören nie in ein Paket.

4.2.23 ist ein Feature-Release auf 4.2.22 (Korrekturen an den Rechtstexten siehe `README-4.2.22.md`, Korrekturen aus dem Audit, 4.2.1 bis 4.2.20, und Zeitleiste siehe `README-4.2.21.md`):

- **Editor.js-Block „Vorfallsanzeige“:** Neben der Zeitleiste erhalten Beiträge und Seiten einen Zeitstrahl für Vorfälle bei einem Anbieter: Ausfall, Beeinträchtigung, Sicherheitsvorfall, Sicherheitslücke, Datenschutzvorfall, Wartung, Update / Patch und Änderung / Ankündigung, in der Cloud, On-Premises oder hybrid. Je Vorfall (bis 50 je Block): Name, Beginn und Ende (Datum mit optionaler Uhrzeit; ohne Ende „andauernd“), berechnete Dauer, Zeitzone MEZ/MESZ oder UTC, Schweregrad, Status, betroffene Dienste, Regionen, Kennung des Anbieters, Auswirkung, Ursache laut Hersteller, Behörde mit Bewertung, Workaround, CVE-Kennungen mit Link auf cve.org, CVSS-Basiswert mit Einstufung und Vektor, „aktiv ausgenutzt“, „behoben in“, bis 6 Links und ein Verlauf mit bis zu 20 Statusmeldungen. Darstellungen Zeitstrahl, Kompakt und Kacheln; Besucher filtern nach Schweregrad, Art, Status und „nur offene Vorfälle“. Doku: `DOC/admin/pages-posts/INCIDENTS.md`.

**Hinweise zum Update:** keine Schemaänderung. Das Paket ist nicht signiert; geprüft wird die SHA-256-Prüfsumme. Der Block steht nach dem Update in der Blockauswahl unter *Layout & Spezial → Vorfallsanzeige*; offene Editor-Tabs neu laden.

Inhalt: `365CMS-4.2.23-update.zip`, `365CMS-4.2.23-full.zip`, `365CMS-4.2.23-update.json`, `365CMS-4.2.23-SHA256SUMS.txt`.
