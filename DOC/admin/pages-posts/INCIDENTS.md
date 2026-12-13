# 365CMS Projektdokumentation | Editor.js-Block „Vorfallsanzeige“

> **Stand:** 2026-12-13 | **Version:** 4.2.24 | **Status:** veröffentlicht
> **Editor.js-Block:** „Vorfallsanzeige“ (`incidents`) | **Service:** `CMS\Services\Incident\IncidentBlock` | **Hooks:** `CMS\Services\FeatureHooks\IncidentHooks`

## English (summary)

The Editor.js block **"Vorfallsanzeige"** (`incidents`, incident timeline) works like the timeline block but is built for incidents at a provider: outages, degradations, security incidents, vulnerabilities, data breaches, maintenance, updates/patches and announcements, in the cloud, on-premises or hybrid. Each of up to **50 incidents** per block has a name, start and end (date with optional time; no end means "ongoing"), type, severity (critical to information), status (investigating, identified, monitoring, resolved, scheduled), deployment (cloud, on-premises, hybrid), affected services, regions, the provider's reference (message ID, KB article), impact, cause according to the vendor, the authority (BSI, CISA, ENISA …) with its assessment, workaround/actions, CVE IDs (linked to cve.org), CVSS base score with rating and vector, an "actively exploited" flag, "fixed in" (version/patch), up to 6 external links and a history of up to 20 status updates. The block can be sorted newest first, oldest first or in editor order; times are entered in German time (CET/CEST) or UTC and rendered as `<time datetime>` with offset, including the computed duration. Three layouts: vertical timeline (severity-coloured markers, open incidents pulse), compact list and cards. On the public page visitors can filter by severity, type and status or show open incidents only (`js/incidents.js`); without JavaScript the full list stays readable. Data is sanitized on save and render (`IncidentBlock::sanitize()`), markup uses classes only (CSP); `css/incidents.css` and `js/incidents.js` are loaded only on pages that render the block.

## Deutsch

### Einfügen

Im Beitrags- oder Seiteneditor über die Blockauswahl *Layout & Spezial → Vorfallsanzeige*, über das **+**-Menü (`/` tippen) oder die Schnellleiste. Ein neuer Block startet mit einem Vorfall, dessen Beginn auf „jetzt“ steht.

### Einstellungen des Blocks

| Feld | Inhalt |
|---|---|
| Überschrift | optional, erscheint über der Anzeige und benennt sie für Screenreader |
| Anbieter / Hersteller | optional, z. B. „Microsoft 365“; erscheint unter der Überschrift (ohne Überschrift im Namen der Region) |
| Darstellung | **Zeitstrahl (vertikal)**, **Kompakt (Liste)**, **Kacheln (Raster)** |
| Reihenfolge | **Neueste zuerst** (Standard), **Älteste zuerst** (jeweils nach Beginn; Vorfälle ohne Beginn am Ende) oder **Reihenfolge im Editor** |
| Zeitzone der Angaben | **Deutschland (MEZ/MESZ)** oder **UTC**; die Anzeige nennt MEZ bzw. MESZ passend zum Datum |
| Filter im Frontend anzeigen | Filterleiste über der Liste (ab zwei Vorfällen), Standard an |

### Vorfälle (höchstens 50)

| Bereich | Felder |
|---|---|
| Vorfall | **Name des Vorfalls**; **Art**: Ausfall, Beeinträchtigung, Sicherheitsvorfall, Sicherheitslücke, Datenschutzvorfall, Wartung, Update / Patch, Änderung / Ankündigung, Sonstiges; **Schweregrad**: Kritisch, Hoch, Mittel, Niedrig, Information; **Status**: Wird untersucht, Ursache erkannt, Behoben (wird beobachtet), Behoben, Geplant; **Betrieb**: Cloud, On-Premises, Hybrid oder nicht angegeben |
| Zeitraum | **Beginn (von)** und **Ende (bis)**, jeweils Datum und optional Uhrzeit. Ohne Ende gilt ein offener Vorfall als „andauernd“, ein behobener oder geplanter als „offen“. Die Dauer („1 Tg. 3 Std. 15 Min.“) berechnet die Anzeige, wenn Beginn und Ende eine Uhrzeit haben |
| Betroffen | **Betroffene Dienste** (durch Komma getrennt, bis 20), **Regionen**, **Kennung des Anbieters** (z. B. Meldungsnummer, KB-Artikel) |
| Auswirkung und Ursache | **Auswirkung**, **Ursache laut Hersteller**, **Behörde** (z. B. BSI, CISA, ENISA, Datenschutzbehörde) mit **Ursache / Bewertung laut Behörde**, **Workaround / Maßnahmen**; Texte mit Fett, Kursiv, Unterstrichen und Zeilenumbrüchen |
| Sicherheit | **CVE-Kennungen** (Format `CVE-JJJJ-NNNN`, bis 20; ungültige Kennungen markiert der Editor), **CVSS-Basiswert** 0–10 (Komma oder Punkt), **CVSS-Vektor**, **Behoben in** (Version / Patch), **Wird aktiv ausgenutzt** |
| Verlauf | bis 20 Statusmeldungen mit Zeitpunkt, optionalem neuen Status und Text, in der eingegebenen Reihenfolge |
| Weitere Informationen | bis 6 Links mit Bezeichnung (Statusseite, Advisory, BSI-Warnung …); http(s) oder relative Adresse |

Vorfälle lassen sich auf- und zuklappen, verschieben (↑/↓), duplizieren und löschen. **Nach Beginn sortieren** ordnet die Einträge im Editor (neueste zuerst, ein zweiter Klick umgekehrt). **Vorschau anzeigen** rendert den Block mit dem Frontend-Renderer und dem Filter.

### Darstellung im Frontend

| Darstellung | Wofür | Aussehen |
|---|---|---|
| Zeitstrahl (vertikal) | Verlauf eines Anbieters über Monate | Linie links, Marker in der Farbe des Schweregrads; offene Vorfälle pulsieren, behobene und geplante haben einen hohlen Marker |
| Kompakt (Liste) | viele Vorfälle, Statusseite | durchgehende Liste ohne Abstände, Farbstreifen je Schweregrad |
| Kacheln (Raster) | Übersicht mehrerer Vorfälle | Karten im Raster (je nach Breite 1–3 Spalten) mit Farbkante oben |

- Jede Karte zeigt die Kennzeichnungen (Schweregrad, Art, Betrieb, Status, „Aktiv ausgenutzt“), den Namen, den Zeitraum mit Zeitzone und Dauer und darunter die Angaben als Beschreibungsliste. CVE-Kennungen verlinken auf `cve.org`, der CVSS-Wert erscheint mit Einstufung (niedrig, mittel, hoch, kritisch nach FIRST). Der Verlauf ist aufklappbar.
- **Filter** (mit JavaScript): Schweregrad, Art und Status (jeweils nur Werte, die vorkommen) und „Nur offene Vorfälle“; ein Zähler nennt die Zahl der angezeigten Vorfälle („2 von 5 Vorfällen“), „Filter zurücksetzen“ hebt alles auf.
- **Ohne JavaScript** erscheinen alle Vorfälle; beim Drucken auch gefilterte.
- **Bewegung reduzieren** (`prefers-reduced-motion`) schaltet das Pulsieren ab.
- Zeiten stehen im HTML als `<time datetime="2026-12-13T08:30+01:00">`; Suchmaschinen und Screenreader lesen den Zeitpunkt eindeutig.

### Technik

| Teil | Datei |
|---|---|
| Sanitizer und Renderer | `CMS/core/Services/Incident/IncidentBlock.php` (`sanitize()`, `render()`, Kontext `frontend`/`preview`, `duration()`, `cvssRating()`) |
| Registrierung, Frontend-Assets | `CMS/core/Services/FeatureHooks/IncidentHooks.php` (EditorJsBlockRegistry; `css/incidents.css` im `<head>`, `js/incidents.js` in `body_end`, nur auf Seiten mit Vorfallsanzeige) |
| Editor-Tool | `CMS/assets/js/editor-blocks/incident-block.js`, Oberfläche `CMS/assets/css/incidents-editor.css` |
| Frontend | `CMS/assets/css/incidents.css`, `CMS/assets/js/incidents.js` (`window.CmsIncidents.init(element)`) |

Bereinigung: höchstens 50 Vorfälle, 20 Dienste, 20 CVE-Kennungen, 6 Links und 20 Verlaufsmeldungen je Vorfall; leere Vorfälle entfallen. Zeitpunkte nur als gültiges Datum (1970–2200) mit optionaler Uhrzeit, Auswahlwerte nur aus den festen Listen, Name, Dienste, Regionen, Kennungen, Behörde und Version als reiner Text, die Texte mit den Inline-Regeln des Editors (`EditorJsHtmlSanitizer::sanitizeInline()`), CVSS nur 0.0–10.0, der Vektor nur im CVSS-Format, Links nur http(s) oder relativ. Die Ausgabe nutzt ausschließlich Klassen (CSP ohne `style`-Attribute). Die SEO-Analyse im Editor liest Name, Auswirkung, Ursachen, Maßnahmen und Verlauf mit.

Automatisierte Tests: Suite „editorjs-blocks“ des Testverzeichnisses (Bereinigung, Ausgabe, Registrierung) und der Browser-Test der Suite (Editor und Frontend-Filter).

[TIMELINE.md](TIMELINE.md) · [POSTS.md](POSTS.md) · [PAGES.md](PAGES.md) · [../../core/SERVICES.md](../../core/SERVICES.md)
