# Interne Bild-Assets

> **English summary:** `CMS/assets/images/` holds the productive 365CMS image resources. Details in German below.

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Aktuell

## Kurzbeschreibung

Der Ordner `CMS/assets/images/` enthält die produktiven 365CMS-Bildressourcen für
Dashboard-Navigation, Logo, Branding und kompakte UI-Flächen. Die Dateien sind
interne Runtime-Assets und kein Drittanbieter-Paket.

## Quellordner

- `CMS/assets/images/`

## Verwendung in 365CMS

- Dashboard-Icons für Admin- und Member-Bereich
- Logos mit Markenzeichen und Text sowie das Markenzeichen ohne Schriftzug (Favicon-Standard)
- kompakte Varianten für Navigation, Header, Badges und Branding

## Aktueller Bildbestand

### Dashboard-Icons

| Datei | Abmessungen | Verwendung |
|---|---:|---|
| `365CMS-DASHBOARD-Admin-100px.png` | 90 × 100 px | Icon im Admin-Header |
| `365CMS-DASHBOARD-Member-100px.png` | 90 × 100 px | Logo und Favicon im Mitgliederbereich |

### Logos mit Text

| Datei | Abmessungen | Verwendung |
|---|---:|---|
| `LOGO_365CMS-75px.png` | 101 × 75 px | kompakte Logo-Fläche |
| `LOGO_365CMS-150px.png` | 203 × 150 px | große Logo-Fläche |

### Logo ohne Schriftzug

| Datei | Abmessungen | Verwendung |
|---|---:|---|
| `LOGO_365CMS-wo_Text-50px.png` | 48 × 50 px | kleines Markenzeichen |
| `LOGO_365CMS-wo_Text-75px.png` | 73 × 75 px | mittleres Markenzeichen |

## Pflege- und Ladehinweise

- Die kanonischen Dateien liegen ausschließlich unter `CMS/assets/images/`.
- Neue Varianten müssen hier ergänzt und in `DOC/FILELIST.md` nachgeführt werden.
- Pfade im PHP-Code sollen über `cms_asset_url('images/<datei>')` erzeugt werden.
- Dateinamen und Varianten nicht still umbenennen, da sie von Admin- und
  Theme-Templates referenziert werden.
- Im Code genutzt werden `LOGO_365CMS-150px.png` (Logo in den
  Schema.org-Daten), `LOGO_365CMS-wo_Text-50px.png` (Standard-Favicon über den
  Filter `site_favicon_default`), `365CMS-DASHBOARD-Admin-100px.png` (Icon im
  Admin-Header, `admin/partials/header.php`), `365CMS-DASHBOARD-Member-100px.png`
  (Logo im Mitgliederbereich und dort Favicon über `site_favicon_default`,
  `member/partials/header.php`) und `plugin-not-found.svg`.
  `LOGO_365CMS-wo_Text-75px.png` ist von außen verlinkt (README im
  Repository-Root und `DOC/README.md`, über `https://365cms.de/assets/images/`).
  `LOGO_365CMS-75px.png` nutzt derzeit nichts; es gehört nur zum Markenbestand.
- Seit 4.3.4 sind die ungenutzten Varianten `LOGO_365CMS-100px.png`,
  `-120px.png`, `-125px.png`, `-wo_Text-150px.png` und die drei reinen
  Schriftzüge `LOGO_365CMS-onlyText-125px/160px/200px.png` nicht mehr
  Teil des Pakets. Wer sie in einem eigenen Theme oder Plugin nutzt, muss sie
  selbst mitliefern.

## Website / GitHub

- Website: –
- GitHub: –