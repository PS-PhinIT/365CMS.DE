# 365CMS Projektdokumentation | Admin: Landingpage

> **Stand:** 2027-01-01 | **Version:** 4.5.3 | **Status:** Stable
> **Route:** `/admin/landing-page` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_landing_page`

## English (summary)

The landing page editor (`CMS/admin/landing-page.php` → `CMS/admin/modules/landing/LandingPageModule.php` → `CMS/admin/views/landing/page.php`) configures a start page made of hero, feature cards, content area and footer. Data is stored in `cms_landing_sections` and served by `CMS\Services\LandingPageService` (sub-services in `CMS/core/Services/Landing/`). The theme decides whether to show it: in **cms-default** the customizer option *Homepage → Mode = Landing* renders `partials/home-landing.php`; otherwise the blog home page is shown.

Since 4.5.1 every input starts empty. The form shows only what you stored; an empty field means the built-in default, and the hint below the field names it. The services still return valid values for themes. Tabs: `header`, `content`, `footer`, `design`, `plugins` (only if a plugin registers), `reset`. Actions: `save_header`, `save_content`, `save_feature`, `delete_feature`, `bulk`, `save_footer`, `save_design`, `save_plugin`, `clear`, `restore`, `discard_backup`. The database update to 4.5.1 removes untouched old default texts, cards, colors and design values once, keeps a backup and logs the number.

## Deutsch

### Aktivierung im Theme

Die Landingpage wird nicht automatisch angezeigt. Im Theme **cms-default**:

1. `/admin/theme-editor?tab=homepage` öffnen,
2. Startseiten-Modus `landing` wählen (Standard `posts` = Blog-Startseite),
3. speichern: die Startseite rendert nun `CMS/themes/cms-default/partials/home-landing.php`, das `LandingPageService` ausliest.

Eigene Themes können den Service ebenso nutzen (`LandingPageService::getInstance()->getHeader()`, `getFeatures()`, `getFooter()`, `getDesign()`, `getContentSettings()`).

Ohne eigene Karten und ohne Text zeigt die Startseite die neuesten Beiträge. Leere Bereiche erscheinen nicht. Über den Reitern steht, ob die Landingpage gerade deine Startseite ist.

### Leere Felder (ab 4.5.1)

Kein Feld ist vorausgefüllt. Die Seite zeigt nur, was du gespeichert hast. Ein leeres Feld heißt: Es gilt der Standard. Welcher das ist, steht unter dem Feld. Leer speichern schreibt keine Vorgaben in die Datenbank.

| Aufruf | Liefert |
|---|---|
| `LandingPageService::getStoredData($type)` | nur Gespeichertes, für Formulare |
| `getHeader()`, `getDesign()`, `getContentSettings()`, `getFooter()`, `getColors()` | gültige Werte für die Ausgabe; leere Felder sind durch den Standard ersetzt, ein leerer Titel durch den Namen der Website |

Die Namen der Array-Schlüssel sind unverändert.

### Reiter und Felder

| Reiter | Felder |
|---|---|
| **Kopf** (`save_header`) | Titel, Abzeichen, Untertitel, Beschreibung, Hintergrundbild, vier Schaltflächen mit Text und Adresse (`buttons[0][text]`, `buttons[0][url]`). Eine Schaltfläche erscheint, wenn beides ausgefüllt ist. Frühere Felder für GitHub, GitLab und CTA stehen hier als Zeilen, sofern sie gefüllt waren. |
| **Inhalt** (`save_content`) | Auswahl `content_type` (Standard, Karten, Text, neueste Beiträge), Anzahl der Beiträge `posts_count` (1 bis 50, leer: 5), Text `content_text` |
| **Inhalt: Karten** (`save_feature`, `delete_feature`, `bulk`) | Titel, Symbol, Text, Reihenfolge `sort_order` (0 bis 999, leer: ans Ende). Mehrere Karten löschst du über die [Mehrfachauswahl](../BULK-ACTIONS.md). |
| **Fuß** (`save_footer`) | Fuß anzeigen, Text, Schaltfläche mit Adresse, Copyright; `{year}` wird zum laufenden Jahr |
| **Gestaltung** (`save_design`) | Farben als `#` mit sechs Stellen, Spalten, Platz des Symbols, Schatten, Rand und runde Ecken der Karten, Farben und Schaltfläche im Fuß. *Wählen* öffnet die Farbwahl und trägt erst danach etwas ein. |
| **Plugins** (`save_plugin`) | nur sichtbar, wenn ein Plugin sich anmeldet (siehe unten) |
| **Leeren** (`clear`, `restore`, `discard_backup`) | siehe unten |

Alle Eingaben laufen durch `LandingSanitizer` (Länge, Farben, Adressen, Listen erlaubter Werte). Wird ein Wert nicht angenommen, bleibt der bisherige und die Meldung nennt das Feld.

### Landingpage leeren

*Leeren* zeigt zuerst, was entfernt wird. Nach der Bestätigung sind Kopf, Inhalt, Karten und Fuß leer. Farben und Gestaltung nur, wenn du den Haken setzt. Schalter und die Zuordnung von Plugins bleiben.

Vorher wird alles gesichert. Unter *Leeren* holst du es einmal zurück. Was du inzwischen neu eingetragen hast, bleibt dabei stehen. Es gibt genau eine Sicherung (Einstellung `landing_content_backup`); ein weiteres Leeren ersetzt sie.

### Was das Update auf 4.5.1 entfernt

Bis 4.5.0 legten Installation und Verwaltung Werbetexte, 18 Karten, Links und Gestaltungswerte an. Das Datenbank-Update entfernt diese Werte einmal, wenn sie unverändert sind. Jede eigene Änderung bleibt. Von den zwölf Karten der 1.x-Reihe sind nur die Titel überliefert; dort bleibt jede Karte stehen, die nach dem Anlegen noch einmal gespeichert wurde. Die Optik ändert sich nicht, weil die entfernten Farben dem heutigen Standard entsprechen. Die Anzahl steht im Audit-Protokoll (`landing.legacy.removed`). Das Entfernte liegt als Sicherung unter *Leeren*. Danach setzt das Update die Einstellung `landing_legacy_removed` und sucht nicht noch einmal.

Erkannt werden die alten Texte über Prüfsummen in `LandingLegacyDefaults`, den Ablauf enthält `LandingContentReset`.

### Plugin-Integration

Plugins melden Landingpage-Bausteine über den Filter `landing_page_plugins` an:

```php
\CMS\Hooks::addFilter('landing_page_plugins', static function (array $plugins): array {
    $plugins['my-events'] = [
        'name'        => 'Event-Teaser',
        'description' => 'Nächste Veranstaltungen',
        'version'     => '1.0.0',
        'targets'     => ['content'],          // erlaubt: header, content, footer
    ];
    return $plugins;
});
```

Im Reiter *Plugins* legt der Administrator fest, in welchem Bereich (`areas[]`) ein Plugin den Standardinhalt ersetzt (Override). Das Theme ruft `LandingPageService::renderPluginOverride($area, $context)` auf.

### Datenmodell

`cms_landing_sections` (`id`, `type`, `data` JSON, `sort_order`). Der `type` unterscheidet Header, Feature, Footer, Design, Content-Einstellungen und Plugin-Overrides. Fehlende Datensätze legt `ensureDefaults()` leer an; nur Schalter haben einen Zustand.

### Verwandte Dokumente

[README.md](README.md) · [../themes-design/CUSTOMIZER.md](../themes-design/CUSTOMIZER.md) · [../../plugins/PLUGIN-DEVELOPMENT.md](../../plugins/PLUGIN-DEVELOPMENT.md)
