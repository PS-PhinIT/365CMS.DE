# 365CMS – Projektdokumentation | Abschnitt: Release-Pakete 4.2.21

## English

This release directory documents the distributable `4.2.21` packages (release date 2026-12-13, database schema `v27`, unchanged since 4.2.0). Both packages contain deployable code only. Installation-specific runtime data (`CMS/config.php`, `CMS/config/app.php`, uploads, caches, logs, backups, private data, marketplace feeds) is never part of a package; the full package only creates the runtime folders with their protection files for fresh installations.

4.2.21 is the final release of the 4.2.x line. It contains the fixes of the audit of 4.2.0 (work packages AP-01 to AP-20; work package *n* is version 4.2.*n*). In addition, 4.2.21 adds the Editor.js block "Zeitleiste" (timeline). Versions 4.2.1 to 4.2.20 were not packaged separately; all of them ship with 4.2.21. Details in `Changelog.md`, sections 4.2.1 to 4.2.21, and in the reports under `DOC_PLAN/audit/audit_2026-11-23/`.

- **Security:** sign-in and session (passkeys, OIDC, LDAP), authorization and object access, input handling, output encoding and headers, uploads and backups, secrets in logs and exports, payments and webhooks, update installation (lock, per-entry CRC32 and size, rollback, optional Ed25519 signature check), CSV formula protection, Semgrep as a blocking CI check.
- **Data and privacy:** consent before tracking, anonymised comments of deleted accounts, complete self-service data export, retention rules, legal texts edited with Editor.js and confirmed as reviewed before saving.
- **Operations and performance:** transactions and lock order on MariaDB 10.11 and MySQL 8.0, reconnect after `wait_timeout`, query budgets per page, required indexes repaired by the schema check, S3-compatible offsite backups with retention by backup time, mail queue backoff.
- **Accessibility:** contrast, focus indicators, reflow at 320 px and 200 % zoom, form errors and labels (axe-core).
- **Editor:** new Editor.js block "Zeitleiste" (timeline) with up to 25 entries, six layouts, milestone and outlook entries; styles and script load only on pages that render a timeline.
- Bundled theme `cms-default` 1.1.1, plugin `cms-importer` 3.1.1.

**Update notes:**

- No schema change (`v27`). After installing the update, open *Admin > Updates* once; the schema check adds missing indexes (`REQUIRED_INDEXES`) without a version change.
- The package is **not signed**. Installations from 4.2.9 on show the notice "no trust anchor stored" and verify the SHA-256 checksum only, as with 4.2.0. Signing starts as soon as the operator stores an Ed25519 trust anchor.
- Legal texts: existing HTML texts are converted to Editor.js blocks when opened. Saving and publishing require the checkbox "Rechtstexte geprüft".
- External theme `cms-phinit`: the core changes for the community templates are included; the matching theme patch (`DOC_PLAN/v4.2.X/nachweise/42X-01-cms-phinit.patch`) is applied in the theme repository.

Contents of the directory:

- `365CMS-4.2.21-update.zip`: update package (code only, no runtime data).
- `365CMS-4.2.21-full.zip`: full package for fresh installations (with `README`, `Changelog.md` and the runtime folders with protection files).
- `365CMS-4.2.21-update.json`: update manifest with the SHA-256 of the update package.
- `365CMS-4.2.21-SHA256SUMS.txt`: checksums of both ZIP files.

The packages of 4.2.0 stay in this directory as the baseline for upgrade tests.

## Deutsch

Dieses Verzeichnis dokumentiert die auslieferbaren Pakete `4.2.21` (Release 13.12.2026, Datenbankschema `v27`, unverändert seit 4.2.0). Update- und Vollpaket enthalten ausschließlich auslieferbaren Code. Installationsspezifische Laufzeitdaten (`CMS/config.php`, `CMS/config/app.php`, Uploads, Caches, Logs, Backups, private Daten, Marketplace-Feeds) gehören nie in ein Paket; das Vollpaket legt für Neuinstallationen nur die Laufzeitordner mit ihren Schutzdateien an.

4.2.21 ist das abschließende Release der 4.2.x-Linie. Es enthält die Korrekturen aus dem Audit von 4.2.0 (Arbeitspakete AP-01 bis AP-20; Arbeitspaket *n* ist Version 4.2.*n*). Dazu kommt mit 4.2.21 der Editor.js-Block „Zeitleiste“. Die Versionen 4.2.1 bis 4.2.20 wurden nicht einzeln gepackt; sie werden alle mit 4.2.21 ausgeliefert. Einzelheiten im `Changelog.md`, Abschnitte 4.2.1 bis 4.2.21, und in den Berichten unter `DOC_PLAN/audit/audit_2026-11-23/`.

- **Sicherheit:** Anmeldung und Sitzung (Passkeys, OIDC, LDAP), Autorisierung und Objektzugriff, Eingaben, Ausgabe-Kodierung und Header, Uploads und Sicherungen, Geheimnisse in Logs und Exporten, Zahlungen und Webhooks, Update-Installation (Sperre, CRC32 und Größe je Eintrag, Rückfall, optionale Ed25519-Signaturprüfung), Formelschutz in CSV-Exporten, Semgrep als blockierende CI-Prüfung.
- **Daten und Datenschutz:** Tracking erst nach Einwilligung, Kommentare gelöschter Konten anonymisiert, vollständige Selbstauskunft, Löschfristen, Rechtstexte mit Editor.js und Bestätigung „Rechtstexte geprüft“ vor dem Speichern.
- **Betrieb und Leistung:** Transaktionen und Sperrfolge auf MariaDB 10.11 und MySQL 8.0, Neuverbindung nach `wait_timeout`, Abfragebudgets je Seite, fehlende Indizes repariert die Schema-Prüfung, Offsite-Sicherung auf S3-kompatible Ziele mit Aufbewahrung nach Sicherungszeit, Wartezeit der Mail-Warteschlange.
- **Barrierefreiheit:** Kontraste, Fokusrahmen, Umbruch bei 320 px und 200 % Zoom, Fehlermeldungen und Beschriftungen in Formularen (axe-core).
- **Editor:** neuer Editor.js-Block „Zeitleiste“ mit bis zu 25 Einträgen, sechs Darstellungen, Meilensteinen und Ausblick; Stile und Skript laden nur auf Seiten mit Zeitleiste.
- Mitgeliefert: Theme `cms-default` 1.1.1, Plugin `cms-importer` 3.1.1.

**Hinweise zum Update:**

- Keine Schemaänderung (`v27`). Nach der Installation *Admin > Updates* einmal öffnen; die Schema-Prüfung legt fehlende Indizes (`REQUIRED_INDEXES`) ohne Versionswechsel an.
- Das Paket ist **nicht signiert**. Installationen ab 4.2.9 zeigen den Hinweis „Kein Vertrauensanker hinterlegt“ und prüfen wie bei 4.2.0 nur die SHA-256-Prüfsumme. Signiert wird, sobald der Betreiber einen Ed25519-Vertrauensanker hinterlegt.
- Rechtstexte: Bestehende HTML-Texte werden beim Öffnen in Editor.js-Blöcke überführt. Speichern und Veröffentlichen verlangen den Haken „Rechtstexte geprüft“.
- Externes Theme `cms-phinit`: Die Core-Änderungen für die Community-Vorlagen sind enthalten; den passenden Theme-Patch (`DOC_PLAN/v4.2.X/nachweise/42X-01-cms-phinit.patch`) spielt der Betreiber im Theme-Repository ein.

Inhalt des Verzeichnisses:

- `365CMS-4.2.21-update.zip`: Update-Paket (nur Code, keine Laufzeitdaten).
- `365CMS-4.2.21-full.zip`: Vollpaket für Neuinstallationen (mit `README`, `Changelog.md` und den Laufzeitordnern mit Schutzdateien).
- `365CMS-4.2.21-update.json`: Update-Manifest mit SHA-256 des Updatepakets.
- `365CMS-4.2.21-SHA256SUMS.txt`: Prüfsummen beider ZIP-Dateien.

Die Pakete von 4.2.0 bleiben als Ausgangsstand für Upgrade-Prüfungen in diesem Verzeichnis.
