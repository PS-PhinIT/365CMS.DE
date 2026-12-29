# Carbon

> **English summary:** Carbon is the central date and time library of 365CMS. Details in German below.

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Carbon:** 3.17.0 | **Status:** Aktiv

## Kurzbeschreibung

`Carbon` ist die zentrale Datums- und Zeitbibliothek in 365CMS.

## Quellordner

- `CMS/assets/Carbon/src/Carbon/` (PSR-4 `Carbon\`, inkl. `Lang/`)
- `CMS/assets/Carbon/lazy/Carbon/` (wird von `Translator`, `CarbonPeriod` und `MessageFormatterMapper` relativ per `__DIR__/../../lazy` geladen. Struktur nicht verändern)

## Verwendung in 365CMS

- `time_ago()` (`CMS/includes/functions/redirects-auth.php`) nutzt Carbon seit 4.3.6 nicht mehr: Die festen deutschen und englischen Texte (`time_ago($zeit, 'en')` → „2 minutes ago“, ohne Angabe Deutsch) ergeben dieselbe Ausgabe, und Carbon samt Übersetzer wird für Beitragslisten nicht mehr geladen
- Lokalisierung über den Carbon-Translator (Symfony Translation)

## Abhängigkeiten

- `symfony/clock` (`CMS/assets/clock/`), `psr/clock` (`CMS/assets/psr/Clock/`)
- `symfony/translation` (`CMS/assets/translation/`), `symfony-contracts`
- `symfony/polyfill-mbstring` nur ohne ext-mbstring
- Nicht übernommen: `Laravel/`, `PHPStan/`, `Cli/` (Framework-/Tooling-Integration) sowie die Abhängigkeit `symfony/polyfill-time` (seit 3.15; nur für Methoden mit `\Time\Duration` wie `diffAsDuration()`, die 365CMS nicht nutzt)

## Website / GitHub

- Website: https://carbonphp.github.io/carbon/
- GitHub: https://github.com/CarbonPHP/carbon
- Packagist: https://packagist.org/packages/nesbot/carbon
- Hinweis (2026-10-04): Das Repository ist von `briannesbitt/Carbon` nach `CarbonPHP/carbon` umgezogen; der Paketname `nesbot/carbon` bleibt gleich.

## Sicherheitsstand

- 27.12.2026 (4.3.4): von 3.15.2 auf 3.17.0 angehoben; behebt quadratische Laufzeit in `Carbon::translateTimeString()` und `CarbonInterval::createFromFormat()`.
- 10.12.2026 (4.2.16): von 3.14.2 auf 3.15.2 angehoben. 3.15.1 und älter brauchen quadratische Rechenzeit für lange Formatzeichenketten in `isoFormat()`/`translatedFormat()` (CVE-2026-141398, GHSA-2v85-79j8-g549) und für lange Dauerangaben in `CarbonInterval::fromString()` (CVE-2026-140253, GHSA-5m4p-gmwq-gpww). 365CMS übergibt Carbon keine Formatzeichenketten oder Dauerangaben aus Benutzereingaben; das Update schließt die Meldung trotzdem.
