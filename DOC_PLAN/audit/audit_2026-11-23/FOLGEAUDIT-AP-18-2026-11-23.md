# AP-18 – Betrieb, Härtung, Wiederherstellung (Version 4.2.18)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-18](../AUDIT-KATALOG-4.2.0.md#ap-18-betrieb-haertung-wiederherstellung). Der Bericht betrifft nur AP-18; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund. Eine Schutzprüfung für die dreifach vorhandene Mindest-PHP-Version ist neu. Sicherung und Wiederherstellung wurden nicht praktisch getestet.

**Nachtrag 06.12.2026:** Gegen einen laufenden Apache 2.4 mit mod_php und den `.htaccess`-Dateien des Repositorys geprüft. Ein Befund (LOW, umgesetzt): Editor-Sicherungen mit `~` am Ende (`index.php~`) wurden als Quelltext ausgeliefert.

**Nachtrag 08.12.2026:** 18.5 statisch geprüft: öffentliche Status- und Health-Endpunkte, `cron.php`, Fehlerseiten, Fehlerreports, Diagnosebericht, Monitoring-Seiten und Alarm-Mails. Öffentlich geht nichts heraus außer `ok`/`error`; alle Admin-Wege verlangen `manage_settings` und CSRF. Zwei Befunde (LOW, umgesetzt): Die Sicherheitsalarm-Mail enthielt komprimierte IPv6-Adressen ungekürzt (TMP-AP18-2), und der zur Weitergabe gedachte Diagnosebericht enthielt E-Mail-Adressen und volle IP-Adressen aus den Logzeilen (TMP-AP18-3).

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 18.1 Webserver-Regeln | ja, mit Befund | `CMS/.htaccess:44–100`: Sperren für `config`, `core`, `logs`, `backups`, `cache`, `private`, `vendor`, `install/*.php`, `.git`, Sicherungsendungen (`.bak`, `.old`, `.orig` …), Paket-Metadaten, ausführbare Endungen und versteckte Dateien in `uploads/`, `uploads/member` und `uploads/import`. Eigene `.htaccess` in `config`, `logs`, `backups`, `private`, `uploads`. nginx-Beispiel in `DOC/INSTALLATION.md` nennt dieselben Verzeichnisse samt `install`, Sicherungsendungen und versteckten Dateien. | nginx nicht laufend geprüft. |
| 18.2 Informationsabfluss | ja (Teil) | 997 von 1 001 PHP-Dateien (ohne `vendor`, `assets`, Laufzeitordner) beginnen mit dem `ABSPATH`-Schutz; die Übrigen sind die Einstiegsdateien `index.php` und `cron.php` sowie zwei reine Klassendateien (`CommunityAccess.php`, `TopicService.php`); fünf Weiterleitungsdateien `admin/logs/*.php` laden Ziele, die selbst geschützt sind. Kein `phpinfo()` im Code; `display_errors` nur im Debug-Modus (`SettingsModule.php:881–887`), Statusprüfung warnt (`StatusService.php:314`). Siehe AP-09 für das Release-Paket. | Versionsangaben in öffentlich lesbaren Dateien (INFO-2). |
| 18.3 `cron.php`, `update.php` | ja | `cron.php`: Konsole oder Geheimnis, Kopf vor Parameter (`cron.php:78–91`); `update.php`: Konsole oder Administrator mit Recht `manage_settings` und CSRF-Token (`update.php:29–63`). | – |
| 18.4 Sicherung, Wiederherstellung | offen | Nicht praktisch getestet. Teile siehe AP-06 (Aufbewahrung, Prüfsummen) und AP-09 (Update-Rückfall). | Wiederherstellung mit einem Backup auf einer Testinstanz. |
| 18.5 Monitoring, Berichte | ja, mit Befund (Nachtrag 08.12.2026) | **Öffentlich:** `GET /api/v1/status` liefert nur `status`, die Version nur für Admins (`core/Routing/ApiRouter.php:168–177`, ebenso `core/Api.php:65–68`); `/health` nur bei eingeschalteter Option, sonst 404, Antwort nur `status`/`database` ohne Fehlertext (`core/Routing/PublicRouter.php:75–99`). Fehlerseiten ohne Ausnahmetext: Fatal-Handler mit fester Seite bzw. JSON (`index.php:210–241`), `index.php:365–456` übergibt dem Theme nur Code und Standardtext, Logzeile redigiert (`$sanitizeFatalLog`); Plugin-Adminseiten zeigen Details nur mit `CMS_DEBUG` (`core/Routing/AdminRouter.php:583–596`). `cron.php`: ohne gültigen Token nur 403 mit festem Text (`cron.php:292–300`), Ausnahmen mit festem Text, Details nur ins Log (`cron.php:321–337`); das Ergebnis des Runners enthält Zähler und Zeitpunkte, keine Meldungstexte (`CronRunnerService.php:261–278, 386–392`, `MailQueueService::processDueJobs`). **Admin:** alle Monitoring- und Diagnoseseiten, Diagnosebericht und Cron-Runner verlangen Rolle `admin`, `manage_settings` und CSRF (`admin/system-monitor-page.php:91–116`, `admin/monitor-cron-runner.php:16–42`, `admin/error-report.php:17–21`); keine delegierbare Ausnahme (`DelegatedAdminAccess::PAGES`). Diagnosebericht: Schlüssel und Werte mit Geheimnissen redigiert, Cron-Token in URLs (`?token=`) ebenfalls, Betriebs-Audit nur Kategorie `system` ohne IP, Fehlerreports nicht enthalten (`SystemInfoModule.php:1921–1996, 3180–3222`); Befund TMP-AP18-3. **Mails:** Sicherheitsalarm nur Zähler, gekürzte IP, Grund/Regel, Pfad ohne Query (`SecurityAlertService.php:517–561, 759–769`), Befund TMP-AP18-2; Fristen-Eskalation der DSGVO-Anträge nur Antrags-ID, Status und Fristen (`DeletionRequestsModule.php:442–456`, `PrivacyRequestsModule.php:412–426`); Test-Mail ohne Systemdaten. Keine ausgehende Telemetrie: Update-Prüfungen senden nur einen festen User-Agent (`UpdateService.php:501–502`). | Hinweise INFO-3 bis INFO-6. |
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

### TMP-AP18-2 · Sicherheitsalarm-Mail mit ungekürzter IPv6-Adresse (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/SecurityAlertService.php:771–791` (`maskIpAddress()`), verwendet für die Beispiele der Alarm-Mail (`buildBruteforceDetailLines`, `buildAntispamDetailLines`, `buildFirewallDetailLines`).
- **Ablauf:** IPv6 wurde am Doppelpunkt zerlegt und nach vier Teilen abgeschnitten. Komprimierte Schreibweise (so liefert sie `REMOTE_ADDR`) hat weniger Teile: `2001:db8::1` → `2001:db8::1::x`, `2a02:8070::77` → `2a02:8070::77::x`, also die volle Adresse plus Anhang. Eingabe: Fehlversuche, Antispam- oder Firewall-Treffer von einer solchen Adresse über der Schwelle → die Mail an die Monitoring-Adresse nennt die Adresse vollständig. Ausgeschriebene Adressen behielten 64 Bit.
- **Auswirkung:** Personenbezogene Daten verlassen das System per Mail, obwohl die Mail laut eigenem Text „datensparsam“ ist und das Kürzen beabsichtigt war. IPv4 war richtig gekürzt.
- **Korrektur:** Kürzen auf 48 Bit. Zusammengeführt mit TMP-AP15 (15.4): `maskIpAddress()` ruft jetzt zentral `TrackingService::anonymizeIp()` auf (z. B. `2001:db8:85a3::`, IPv4 `203.0.113.0`) statt einer eigenen Kopie.
- **Regression:** `TESTS/security/monitoring-reports.php` (komprimierte und ausgeschriebene IPv6, IPv4, ungültige Eingabe); ohne die Korrektur rot. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP18-3 · Diagnosebericht enthält E-Mail- und volle IP-Adressen aus Logzeilen (LOW, umgesetzt)

- **Fundstelle:** `CMS/admin/modules/system/SystemInfoModule.php:1958–1996` (`buildDiagnosticReportLogPayload()`: je 40 Einträge der fünf neuesten Logdateien unverändert) und `:3209–3222` (`redactDiagnosticExportString()`: nur Geheimnisse). Quellen: `CmsAuthPageService.php:635–637, 652–654` (E-Mail-Adresse bei Ratenbegrenzung des Passwort-Resets), `core/Routing/PublicRouter.php:103–118` (volle Client-IP bei Aufruf der Altroute `/media-proxy.php`), `cron.php:272–276` (volle Adresse bei Web-Cron mit Query-Token ohne HTTPS).
- **Ablauf:** Anonymer Aufruf von `/media-proxy.php` oder Passwort-Reset-Anfragen über dem Limit → Logzeile mit IP bzw. E-Mail-Adresse → Admin lädt unter `/admin/diagnose` oder `/admin/logs` den Diagnosebericht → `logs/recent-cms-logs.json` im ZIP enthält die Adressen im Klartext. Der Bericht ist zur Weitergabe an den Support gedacht (`DOC/admin/diagnose/DIAGNOSE.md`), sein Hinweis nannte nur Geheimnisse.
- **Auswirkung:** Personenbezogene Daten von Mitgliedern und Besuchern im Export über das für die Fehlersuche Nötige hinaus (Katalog 18.5, AP-17). Die Logansicht im Admin bleibt unverändert, dort dienen die Zeilen dem Betrieb.
- **Korrektur:** `maskDiagnosticPersonalData()` nach der Geheimnis-Redaktion für jeden Text im Bericht: E-Mail-Adressen auf `***@domain`, IPv4/IPv6 wie bei Seitenaufrufen gekürzt (`TrackingService::anonymizeIp`); Kandidaten werden mit `filter_var(…, FILTER_VALIDATE_IP)` geprüft, damit Versionen, Uhrzeiten und `Klasse::methode` unverändert bleiben. Hinweis im Manifest und in `DIAGNOSE.md` ergänzt.
- **Regression:** `TESTS/security/monitoring-reports.php` (Logzeilen mit E-Mail, IPv4, IPv6 ausgeschrieben und komprimiert am Satzende, Cron-Token, Passwortschlüssel; Versionen, Uhrzeit und Klassenname unverändert); ohne die Korrektur sieben Prüfungen rot. **Status:** umgesetzt. **Konfidenz:** hoch.

## Hinweise ohne Änderung

- **INFO-2:** `update.json`, `LICENSE`, `lang/*.yaml` und `themes/*/theme.json` sind öffentlich lesbar; `update.json` und `theme.json` nennen die Version. Für ein quelloffenes CMS mit öffentlichem Update-Kanal vertretbar.
- **INFO-3 (Nachtrag 08.12.2026):** Der Diagnosebericht enthält weiter absolute Serverpfade (Logdateien, Rechteprüfung, `session_save_path`, `temp_dir`), Hostname und Datenbankname (`SystemService::getSystemInfo()`, `checkFilePermissions()`, `getCmsLogFiles()`). Empfänger ist ein angemeldeter Admin, der den Bericht bewusst weitergibt; für die Fehlersuche sind die Angaben nützlich. Seit diesem Nachtrag in `DIAGNOSE.md` genannt.
- **INFO-4 (Nachtrag 08.12.2026):** `StatusService` (`getFullStatus()`, Prüfungen mit Ausnahmetext und absoluten Pfaden) ist nur im Container registriert (`Bootstrap.php:480–482`) und wird nirgends aufgerufen; kein Ausgabeweg. `MONITORING.md` nannte ihn fälschlich als Quelle der Health-Check-Seite, korrigiert.
- **INFO-5 (Nachtrag 08.12.2026):** `cron.php` hängt in den Ausgabemodi `json`/`text` Ausgaben des Bootstrap als `captured_output` an, auch an die 403-Antwort ohne Token. Ausgaben entstehen dort nur mit `display_errors` (Debug-Modus), der sie ohnehin auf jeder Seite zeigt.
- **INFO-6 (Nachtrag 08.12.2026):** `BackupService::emailDatabaseBackup()` würde einen unverschlüsselten SQL-Dump per Mail versenden; die Methode ist an keine Oberfläche und keinen Cron angebunden (bekannt, `BackupService.php:8`, `BACKUP.md`).
- **INFO-1:** Die Mindestversion steht an drei Stellen. `config.php` kann nicht `Version::MIN_PHP` lesen, weil es vor dem Autoloader und der PHP-Version-Prüfung läuft; die Schutzprüfung ersetzt den fehlenden Zusammenhang.

## Testlauf und Übergabe

Skriptsuchen; Gesamtlauf aller Suiten grün.

Nachtrag 08.12.2026: PHP 8.3.6 CLI, ohne Datenbank. `security` grün; die neue Prüfung `monitoring-reports.php` ist ohne die beiden Korrekturen mit zehn Fehlern rot. Gesamtlauf `php TESTS/run-all.php` grün.

**Offen:** 18.4; nginx gegen einen laufenden Server; Diagnosebericht und Alarm-Mail einmal auf einer Testinstallation mit echten Logzeilen erzeugen (Laufzeitgegenprobe zu 18.5).
