# HTMLPurifier

> **Stand:** 2026-12-27 | **Version:** 4.3.4 | **Status:** Stable
> **English summary:** HTMLPurifier sanitizes HTML output on the server side. Details in German below.

## Kurzbeschreibung

`HTMLPurifier` bereinigt HTML-Ausgaben sicher und schützt vor unsauberen oder gefährlichen Inhalten.

## Quellordner

- `CMS/assets/htmlpurifier/`

## Verwendung in 365CMS

- zentrale Nutzung in `CMS/core/Services/PurifierService.php`
- Delegation zusätzlich über `CMS/includes/functions.php`
- Einstiegspunkt ist ausschließlich `HTMLPurifier.auto.php` (über `CMS/assets/autoload.php` und `VendorRegistry`); die alternativen Upstream-Einstiegspunkte `HTMLPurifier.kses.php`, `.func.php`, `.includes.php`, `.safe-includes.php`, `.path.php` und `.composer.php` sowie die Entwicklervorlage `DefinitionCache/Decorator/Template.php.in` sind seit 4.3.4 nicht mehr enthalten

## Website / GitHub

- Website: https://htmlpurifier.org/
- GitHub: https://github.com/ezyang/htmlpurifier