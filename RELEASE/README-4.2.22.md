# 365CMS – Projektdokumentation | Abschnitt: Release-Pakete 4.2.22

## English

This release directory documents the distributable `4.2.22` packages (release date 2026-12-13, database schema `v27`, unchanged since 4.2.0). Both packages contain deployable code only; installation-specific runtime data is never part of a package.

4.2.22 is a patch release on top of 4.2.21 (see `README-4.2.21.md` for the audit fixes of 4.2.1 to 4.2.20 and the timeline block):

- **Legal texts:** "Bereich speichern" under *Legal → Legal texts* now also writes the reviewed text into the assigned page. Before, only the setting was saved and the public page kept the old text until "Speichern und Seite erstellen/aktualisieren" was used. Only the content changes; title, address and status of the page stay as set. Each update creates a page revision and an audit entry `legal.page.content_sync`.
- **Legal texts, blocks:** legal texts now allow the same EditorJS blocks as pages (spacer, delimiter, columns, image, button, accordion, media + text). Before, saving removed everything except text blocks, so spacers and layout blocks never reached the assigned page. The content is sanitized exactly like page content.

**Update notes:** no schema change. The package is not signed; the SHA-256 checksum is verified. After the update, open each legal text area once, tick "Rechtstexte geprüft" and save, so that the assigned pages receive the current text. Blocks removed by an earlier version are not restored automatically; insert them again in the editor.

Contents: `365CMS-4.2.22-update.zip`, `365CMS-4.2.22-full.zip`, `365CMS-4.2.22-update.json`, `365CMS-4.2.22-SHA256SUMS.txt`.

## Deutsch

Dieses Verzeichnis dokumentiert die auslieferbaren Pakete `4.2.22` (Release 13.12.2026, Datenbankschema `v27`, unverändert seit 4.2.0). Update- und Vollpaket enthalten ausschließlich auslieferbaren Code; installationsspezifische Laufzeitdaten gehören nie in ein Paket.

4.2.22 ist ein Patch-Release auf 4.2.21 (Korrekturen aus dem Audit, 4.2.1 bis 4.2.20, und Zeitleiste siehe `README-4.2.21.md`):

- **Rechtstexte:** „Bereich speichern“ unter *Rechtliches → Rechtstexte* schreibt den geprüften Text jetzt auch in die zugeordnete Seite. Bisher wurde nur die Einstellung gespeichert, die öffentliche Seite zeigte den alten Text, bis „Speichern und Seite erstellen/aktualisieren“ benutzt wurde. Geändert wird nur der Inhalt; Titel, Adresse und Status der Seite bleiben. Jede Aktualisierung legt eine Revision der Seite und einen Audit-Eintrag `legal.page.content_sync` an.
- **Rechtstexte, Blöcke:** Rechtstexte erlauben jetzt dieselben EditorJS-Blöcke wie Seiten (Abstand, Trenner, Spalten, Bild, Button, Akkordeon, Bild + Text). Bisher entfernte das Speichern alles außer Textblöcken, sodass Abstände und Layout-Blöcke nie in der zugeordneten Seite ankamen. Bereinigt wird genauso wie bei Seiteninhalten.

**Hinweise zum Update:** keine Schemaänderung. Das Paket ist nicht signiert; geprüft wird die SHA-256-Prüfsumme. Nach dem Update jeden Rechtstext-Bereich einmal öffnen, „Rechtstexte geprüft“ setzen und speichern, damit die zugeordneten Seiten den aktuellen Text erhalten. Von einer früheren Version entfernte Blöcke kehren nicht von selbst zurück; sie müssen im Editor neu eingefügt werden.

Inhalt: `365CMS-4.2.22-update.zip`, `365CMS-4.2.22-full.zip`, `365CMS-4.2.22-update.json`, `365CMS-4.2.22-SHA256SUMS.txt`.
