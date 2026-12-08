# AP-18 – Betrieb, Härtung, Wiederherstellung (Version 4.2.18)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-18](../AUDIT-KATALOG-4.2.0.md#ap-18-betrieb-haertung-wiederherstellung). Der Bericht betrifft nur AP-18; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund. Eine Schutzprüfung für die dreifach vorhandene Mindest-PHP-Version ist neu. Sicherung und Wiederherstellung wurden nicht praktisch getestet.

**Nachtrag 06.12.2026:** Gegen einen laufenden Apache 2.4 mit mod_php und den `.htaccess`-Dateien des Repositorys geprüft. Ein Befund (LOW, umgesetzt): Editor-Sicherungen mit `~` am Ende (`index.php~`) wurden als Quelltext ausgeliefert.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 18.1 Webserver-Regeln | ja, mit Befund | `CMS/.htaccess:44–100`: Sperren für `config`, `core`, `logs`, `backups`, `cache`, `private`, `vendor`, `install/*.php`, `.git`, Sicherungsendungen (`.bak`, `.old`, `.orig` …), Paket-Metadaten, ausführbare Endungen und versteckte Dateien in `uploads/`, `uploads/member` und `uploads/import`. Eigene `.htaccess` in `config`, `logs`, `backups`, `private`, `uploads`. nginx-Beispiel in `DOC/INSTALLATION.md` nennt dieselben Verzeichnisse samt `install`, Sicherungsendungen und versteckten Dateien. | nginx nicht laufend geprüft. |
| 18.2 Informationsabfluss | ja (Teil) | 997 von 1 001 PHP-Dateien (ohne `vendor`, `assets`, Laufzeitordner) beginnen mit dem `ABSPATH`-Schutz; die Übrigen sind die Einstiegsdateien `index.php` und `cron.php` sowie zwei reine Klassendateien (`CommunityAccess.php`, `TopicService.php`); fünf Weiterleitungsdateien `admin/logs/*.php` laden Ziele, die selbst geschützt sind. Kein `phpinfo()` im Code; `display_errors` nur im Debug-Modus (`SettingsModule.php:881–887`), Statusprüfung warnt (`StatusService.php:314`). Siehe AP-09 für das Release-Paket. | Versionsangaben in öffentlich lesbaren Dateien (INFO-2). |
| 18.3 `cron.php`, `update.php` | ja | `cron.php`: Konsole oder Geheimnis, Kopf vor Parameter (`cron.php:78–91`); `update.php`: Konsole oder Administrator mit Recht `manage_settings` und CSRF-Token (`update.php:29–63`). | – |
| 18.4 Sicherung, Wiederherstellung | offen | Nicht praktisch getestet. Teile siehe AP-06 (Aufbewahrung, Prüfsummen) und AP-09 (Update-Rückfall). | Wiederherstellung mit einem Backup auf einer Testinstanz. |
| 18.5 Monitoring, Berichte | offen | Nicht geprüft. | Datenabfluss in Status- und Fehlerberichten. |
| 18.6 Plattformprüfung | ja | `CMS/config.php:29–50` bricht bei zu alter PHP-Version ab; derselbe Wert (8.4.1) steht im Installer (`InstallerService.php:607`) und in `Version::MIN_PHP`. Neue Schutzprüfung `TESTS/security/platform-minimum.php` hält die drei Stellen gleich (Mutante mit 8.3.0 in `config.php` wird erkannt). | Prüfung der PHP-Erweiterungen beim Start (nur im Installer geprüft). |

## Abweichungen

### TMP-AP18-1 · Editor-Sicherungen mit `~` werden ausgeliefert (LOW, umgesetzt)

- **Fundstelle:** `CMS/.htaccess:65–66`, nginx-Beispiel `DOC/INSTALLATION.md` (beide Sprachfassungen).
- **Ablauf:** Die Sperre für Sicherungsdateien kannte `.bak`, `.old`, `.orig`, `.save`, `.swp`, `.swo`, `.tmp`, `.dist`, aber nicht das `~`, das viele Editoren (Emacs, gedit, nano mit Sicherung) anhängen. Gemessen mit Apache 2.4 und mod_php: `/index.php~` lieferte den PHP-Quelltext aus (HTTP 200).
- **Auswirkung:** Quelltext-Offenlegung für jede im Webroot bearbeitete Datei. Zugangsdaten liegen in `config/` (dort greift die Verzeichnissperre); eine Kopie der Stub-Datei `config.php~` oder einer angepassten Theme-Datei wäre lesbar.
- **Korrektur:** Regel um `~` erweitert: `RewriteRule (?:\.(?:bak|old|orig|save|swp|swo|tmp|dist)|~)$ - [F,L,NC]`, nginx-Beispiel entsprechend. Nachgemessen: `/index.php~`, `/INDEX.PHP~`, `/includes/functions.php~` 403; Startseite, Beitrag, Theme- und Admin-CSS weiter 200.
- **Regression:** `TESTS/security/webserver-rules.php` (Regel aus `.htaccess` und beiden nginx-Beispielen gegen gesperrte und erlaubte Pfade); mit der alten Regel rot. **Status:** umgesetzt. **Konfidenz:** hoch.

Laufzeitmessung (Apache 2.4.58, mod_php 8.3, mod_rewrite, `AllowOverride All`, Testkopie mit MariaDB):

| Anfrage | Ergebnis |
|---|---|
| `config/app.php`, `config/`, `logs/`, `backups/`, `cache/`, `private/`, `vendor/autoload.php`, `core/Bootstrap.php`, `.git/HEAD`, `.env`, `composer.json`, `config.php`, `index.php.bak`, `install/`, `install/index.php`, `cron.php`, `update.php`, Verzeichnislisten (`uploads/`, `assets/`, `lang/`, `views/`) | 403 |
| `uploads/*.php`, `.phtml`, `.phar`, `.PhP`, `.php7`, `.php5` (Unterordner), `.shtml`, `.user.ini`, `.htaccess` | 403, nichts ausgeführt |
| `uploads/x.php.jpg` | 200 als `image/jpeg`, nicht ausgeführt (Handler nur für die letzte Endung); das Hochladen lehnt Doppelendungen ab (`MediaService.php:576`) |
| `uploads/x.html`, `uploads/x.svg` | 200, aber CSP ohne Inline-Skript; HTML, SVG und JS lässt der Upload nicht zu |
| `includes/functions.php`, `themes/cms-default/functions.php`, `plugins/cms-importer/cms-importer.php` | 200 mit 0 Byte (Direktaufruf-Schutz) |
| `admin/index.php`, `member/index.php` | 404 über den Router |
| 18 Anfragen mit Array-Parametern, Nullbytes, ungültigem UTF-8 und Überlauf-Zahlen auf Startseite, Suche, Blog, Feed, Sitemap, Anmeldung, Newsletter, API | keine Fehlermeldung, kein Pfad, kein SQL-Text in der Antwort |

## Hinweise ohne Änderung

- **INFO-2:** `update.json`, `LICENSE`, `lang/*.yaml` und `themes/*/theme.json` sind öffentlich lesbar; `update.json` und `theme.json` nennen die Version. Für ein quelloffenes CMS mit öffentlichem Update-Kanal vertretbar.
- **INFO-1:** Die Mindestversion steht an drei Stellen. `config.php` kann nicht `Version::MIN_PHP` lesen, weil es vor dem Autoloader und der PHP-Version-Prüfung läuft; die Schutzprüfung ersetzt den fehlenden Zusammenhang.

## Testlauf und Übergabe

Skriptsuchen; Gesamtlauf aller Suiten grün.

**Offen:** 18.4, 18.5; nginx gegen einen laufenden Server.
