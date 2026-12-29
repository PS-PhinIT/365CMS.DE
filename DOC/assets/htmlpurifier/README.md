# HTMLPurifier

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Stable
> **English summary:** HTMLPurifier sanitizes HTML output on the server side. Details in German below.

## Kurzbeschreibung

`HTMLPurifier` bereinigt HTML-Ausgaben sicher und schützt vor unsauberen oder gefährlichen Inhalten.

## Quellordner

- `CMS/assets/htmlpurifier/`

## Verwendung in 365CMS

- zentrale Nutzung in `CMS/core/Services/PurifierService.php`
- Delegation zusätzlich über `CMS/includes/functions.php`
- Definitionscache (seit 4.3.6): nur `CMS/cache/htmlpurifier/`. Ist das Verzeichnis nicht anleg- oder beschreibbar (oder ein Symlink), cacht `PurifierService` nicht (`Cache.DefinitionImpl = null`, kostet nur Rechenzeit) und schreibt einmal je Prozess eine Warnung in den Kanal `purifier`. Bis 4.3.5 fiel er auf `<temp>/365cms-htmlpurifier` zurück. Dort konnte ein anderer lokaler Benutzer eines gemeinsamen Servers eine manipulierte Definition ablegen, die HTMLPurifier per `unserialize()` liest (z. B. eine, die `<script>` durchlässt). Ein vorhandenes `<temp>/365cms-htmlpurifier` wird nicht mehr gelesen und kann gelöscht werden.
- Einstiegspunkt ist ausschließlich `HTMLPurifier.auto.php` (über `CMS/assets/autoload.php` und `VendorRegistry`); die alternativen Upstream-Einstiegspunkte `HTMLPurifier.kses.php`, `.func.php`, `.includes.php`, `.safe-includes.php`, `.path.php` und `.composer.php` sowie die Entwicklervorlage `DefinitionCache/Decorator/Template.php.in` sind seit 4.3.4 nicht mehr enthalten

## Website / GitHub

- Website: https://htmlpurifier.org/
- GitHub: https://github.com/ezyang/htmlpurifier