# 365CMS Projektdokumentation | Admin: Theme-Customizer

> **Stand:** 2026-12-29 | **Version:** 4.3.10 | **Status:** Stable
> **Route:** `/admin/theme-editor` (Menü „Theme-Editor“) | **Capability:** `manage_settings` | **CSRF-Aktion (Theme):** `theme_customizer`

## English (summary)

`/admin/theme-editor` embeds the **customizer of the active theme**: `CMS/admin/theme-editor.php` validates and includes `<theme>/admin/customizer.php` inside the admin layout. Values are stored per theme in `cms_theme_customizations` via `CMS\Services\ThemeCustomizer` and turned into CSS variables by `ThemeCustomizer::generateCSS()`. If the theme has no customizer, or the file is unsafe, the fallback view `views/themes/customizer-missing.php` explains why.

## Deutsch

### Ablauf beim Aufruf

1. `theme-editor.php` ermittelt das aktive Theme (`ThemeManager::getActiveThemeSlug()`).
2. Die Datei `<theme>/admin/customizer.php` wird vor dem Einbinden geprüft:
   - muss innerhalb des Theme-Verzeichnisses liegen und lesbar sein,
   - höchstens **256 KB**, keine Binärdaten,
   - gültige PHP-Syntax,
   - keine riskanten Aufrufe (`eval`, `exec`, `system`, `shell_exec`, `passthru`, `proc_open`, `popen`, `base64_decode`).
3. Schlägt eine Prüfung fehl, erscheint `views/themes/customizer-missing.php` mit Ursache (z. B. `customizer_syntax_invalid`, `customizer_unsafe_code`) und Lösungshinweis. Für die Korrektur steht der [Theme-Explorer](EDITOR.md) bereit.

### Customizer des Themes `cms-default`

Konfiguration: `CMS/themes/cms-default/admin/customizer/config.php`, Hilfsfunktionen `customizer/helpers.php`, Oberfläche `customizer/partials/page.php`. Bereiche (Tabs, `?tab=`):

| Tab | Inhalt (Auszug) |
|---|---|
| `header`: Header & Logo | Logo-Typ (Bild/Text), Logo-Bild, -Höhe, -Text (leer = Seitenname aus den Einstellungen), Tagline, Titel neben Logo, Such-, Anmelde- und Registrieren-Button, Farbstreifen |
| `navigation` | Leiste unter dem Header, Hamburger-Menü, Schriftgröße, Großbuchstaben, Buchstabenabstand |
| `layout`: Layout & Design | Maximale Seitenbreite, Sticky Header, Inhaltslayout, Textspaltenbreite, Eckradius, Kartenabstand, „Nach oben“-Button |
| `colors`: Farben | Akzent/Hover, Textfarben (primär, weich, gedämpft), Hintergrund, Surface, Trennlinien, kräftige Linien (`rule_heavy_color`, seit 4.3.6), Rahmen der Eingabefelder (`input_border_color`, seit 4.3.6; zu helle Werte werden abgedunkelt, bis sie gegen Fläche, Seitenhintergrund und getönte Fläche 3:1 erreichen), Header, Links, Kategorie-Leiste u. a. Der Seitenhintergrund (`ground_color`) bestimmt seit 4.3.6 auch die Farbe der Browserleiste (`theme-color`). |
| `typography` | Schriften und Größen (lokale Schriften aus der [Schriftverwaltung](FONTS.md)) |
| `footer` | Oberer Footer-Menübereich an/aus (`show_footer_menu_area`), Spalten, Texte, Farben, Legal-Leiste |
| `newsletter`: Newsletter-Widget | Titel, Beschreibung und Button-Text des Newsletter-Widgets in der Seitenleiste (seit 4.2.13). Der Button führt seit 4.3.6 auf die Anmeldeseite des Newsletter-Moduls (`/newsletter`, englisch `/en/newsletter`) |
| `blog`: Blog & Artikel | Darstellung von Archiven und Einzelbeiträgen |
| `homepage`: Startseite | Aufbau der Startseite |
| `advanced`: Erweitert | Zusätzliches CSS und Expertenoptionen |

Die Kontaktangaben der Kontaktseite (Anschrift, Telefon, angezeigte E-Mail, Erreichbarkeit, Empfänger) stehen nicht im Customizer, sondern unter *Einstellungen › Allgemein › Website & URL › Kontaktangaben* ([../system-settings/SYSTEM.md](../system-settings/SYSTEM.md)); sie gelten themeübergreifend und werden auch vom Formular-Mailer und der Community gelesen.

### Prüfung beim Speichern (seit 4.3.6, Theme 1.2.0)

Jedes Feld wird nach seinem Typ geprüft (`cms_default_theme_customizer_sanitize_field()` in `customizer/helpers.php`). Ungültige Eingaben werden nicht gespeichert, der bisherige Wert bleibt, und die Meldung nennt die betroffenen Felder („nur teilweise gespeichert“). Dasselbe gilt, wenn die Datenbank einen Wert nicht schreibt.

| Feldtyp | Erlaubt |
|---|---|
| Farbe | Hex-Farbe `#rgb`, `#rgba`, `#rrggbb`, `#rrggbbaa` oder leer (Vorgabe des Themes) |
| Zahl | Ganze Zahl zwischen `min` und `max` aus `config.php` (z. B. Basis-Schriftgröße 10–32 px, Seitenbreite 600–2400 px) |
| Auswahl | Nur die angebotenen Optionen |
| Bild | `http(s)://…` oder Pfad der Website |
| Link (Social-Links, CTA-Ziel der Startseite) | `https://…`, `http://…`, `mailto:`, `tel:`, Pfad wie `/blog` oder Anker `#…` |
| Buchstabenabstand | CSS-Länge wie `0`, `0.05em`, `-0.02em`, `2px` |
| Zeilenhöhe | Zahl von 1 bis 3 |
| Text | Ohne Steuerzeichen, höchstens 500 Zeichen |
| Eigenes CSS, Head- und Footer-Code | Unverändert (Code von Administratoren), höchstens 64 KB |

Auch bei der Ausgabe prüft das Theme: Farben und Längen im `<style>`-Block, gespeicherte Schriftstapel des Font-Managers (nur Buchstaben, Ziffern, Leerzeichen, Komma, Bindestrich, Unterstrich, Anführungszeichen) und Social-Links im Footer. Ältere ungültige Werte fallen dort auf die Vorgabe zurück bzw. entfallen.

### Speicherung

- Tabelle `cms_theme_customizations` (`theme_slug`, `setting_category`, `setting_key`, `setting_value`, optional `user_id`; eindeutig je Theme/Kategorie/Schlüssel/Benutzer).
- API: `ThemeCustomizer::instance()->get($category, $key, $default)`, `set()`, `setMultiple()`, `reset()`, `resetAll()`, `export()`, `import()`.
- `ThemeCustomizer::generateCSS()` erzeugt die CSS-Variablen, die `ThemeManager::renderCustomStyles()` im `<head>` ausgibt.
- Werte gelten **pro Theme**; nach einem Theme-Wechsel greifen die Einstellungen des neuen Themes.

### Eigener Customizer in einem Theme

Ein Theme stellt seinen Customizer bereit, indem es `admin/customizer.php` mitliefert. Die Datei erhält `$embedInAdminLayout` und sollte ein CSRF-Token (eigene Aktion, z. B. `theme_customizer`) erzeugen und prüfen. Details: [../../theme/THEME-DEVELOPMENT.md](../../theme/THEME-DEVELOPMENT.md).

### Verwandte Dokumente

[EDITOR.md](EDITOR.md) · [FONTS.md](FONTS.md) · [../../theme/DESIGN-SYSTEM.md](../../theme/DESIGN-SYSTEM.md)
