# Symfony Translation

> **English summary:** Symfony Translation handles internationalization (`lang/de.yaml`, `lang/en.yaml`). Details in German below.

> **Stand:** 2026-12-29 | **Version:** 4.3.10 | **Bibliothek:** Symfony Translation 8.2.2 | **Status:** Aktiv

## Kurzbeschreibung

`Symfony Translation` übernimmt die Internationalisierung von 365CMS.

## Quellordner

- `CMS/assets/translation/`
- `CMS/assets/yaml/` (`symfony/yaml` 8.2.2 zum Parsen von `CMS/lang/*.yaml`)

## Verwendung in 365CMS

- zentrale Nutzung in `CMS/core/Services/TranslationService.php`: Kataloge werden per Symfony Yaml geparst und je Domain über den `ArrayLoader` registriert (der `YamlFileLoader` würde `default:` zu `default.Key` abflachen). Der geparste Katalog liegt im CacheManager (Schlüssel `lang_catalog_<Sprache>_<Prüfsumme>` aus Pfad, Änderungszeit und Größe der Sprachdatei, 24 Stunden); eine geänderte Sprachdatei wird beim nächsten Aufruf neu gelesen, „Cache leeren“ leert auch die Kataloge
- seit 4.3.6 lädt `TranslationService` nur die Sprachen, die eine Anfrage tatsächlich nutzt (eine deutsche Seite liest `en.yaml` nicht mehr), und legt den geparsten Katalog zusätzlich als PHP-Datei unter `cache/lang/` ab (`<sprache>-<Prüfsumme>.php`, Rechte 0644, damit Webserver, Cron und Konsole unter verschiedenen Benutzern dieselbe Datei lesen). OPcache hält sie im Speicher, sodass die meisten Anfragen weder YAML parsen noch den Cache deserialisieren. Der Dateiname enthält eine HMAC aus Pfad, Änderungszeit und Größe der Sprachdatei mit dem Schlüssel der Installation; eine geänderte Sprachdatei ergibt einen neuen Namen, alte Fassungen werden entfernt, fremde Dateien im Ordner werden nie eingebunden. Ist `cache/lang/` nicht beschreibbar oder die Datei für den aktuellen Benutzer nicht lesbar, gilt ohne Warnung der bisherige Weg über den CacheManager
- unbekannte Keys laufen über `MessageCatalogue::has()` direkt in den Fallback-Katalog
- Plugin-Bestand: Es gibt keine Plugin-Kataloge, geladen wird nur `CMS/lang/<Sprache>.yaml`. Die Schlüssel der externen Plugins (`cms_events.*`, `cms_experts.*`, `cms_companies.*`, `cms_speakers.*`) liegen deshalb im Core-Katalog und bleiben dort, auch wenn der Core sie nicht verwendet. Ungenutzte Core-Schlüssel werden dagegen entfernt
- zusätzlich Basis der Carbon-Lokalisierung

## Abhängigkeiten

- `symfony-contracts` (Translation-Contracts 3.8.1), `symfony/polyfill-mbstring` (nur ohne ext-mbstring)
- PHP `>= 8.4.1` (Symfony 8.2)
- Nicht übernommen: `Command/`, `DataCollector/`, `DependencyInjection/`, `Extractor/`, `DataCollectorTranslator` (Framework-/Tooling-Integration)

## Website / GitHub

- Website: https://symfony.com/components/Translation
- GitHub: https://github.com/symfony/translation
- YAML-Parser für die Sprachkataloge: https://symfony.com/components/Yaml / https://github.com/symfony/yaml