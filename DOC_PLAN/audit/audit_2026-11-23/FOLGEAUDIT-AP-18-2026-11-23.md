# AP-18 – Betrieb, Härtung, Wiederherstellung (Version 4.2.18)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-18](../AUDIT-KATALOG-4.2.0.md#ap-18-betrieb-haertung-wiederherstellung). Der Bericht betrifft nur AP-18; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund. Eine Schutzprüfung für die dreifach vorhandene Mindest-PHP-Version ist neu. Sicherung und Wiederherstellung wurden nicht praktisch getestet.

**Nachtrag 06.12.2026:** Gegen einen laufenden Apache 2.4 mit mod_php und den `.htaccess`-Dateien des Repositorys geprüft. Ein Befund (LOW, umgesetzt): Editor-Sicherungen mit `~` am Ende (`index.php~`) wurden als Quelltext ausgeliefert.

**Nachtrag 08.12.2026:** 18.4 praktisch gegen MariaDB 10.11 geprüft (neue Suite `TESTS/backup-restore`, läuft im CI-Job „Test-Suiten mit MariaDB 10.11“ mit). `BackupService` hat Datenbank- und Vollbackups ohne und mit Verschlüsselung erzeugt, geprüft (auch mit Restore-Dry-Run) und in leere Datenbanken, nach Datenänderung und aus einer nachgebildeten Offsite-Kopie zurückgespielt. Danach wurden alle Tabellen in Struktur und Zeilen verglichen. Drei Befunde (zweimal MEDIUM, einmal LOW, alle umgesetzt): Wiederherstellungen in einer anderen Sitzungszone verschoben alle `TIMESTAMP`-Werte. Ein Dump, der mittendrin scheiterte, hinterließ einen Teil-Restore ohne Rückfall. Sonderzeichen in Bezeichnern lösten genau das aus oder ließen Tabellen ohne Hinweis aus dem Backup fallen. Beschädigte, gekürzte, ausgetauschte und manipulierte Backups sowie ein fehlender Schlüssel werden abgelehnt; die Ziel-Datenbank bleibt dabei unverändert.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 18.1 Webserver-Regeln | ja, mit Befund | `CMS/.htaccess:44–100`: Sperren für `config`, `core`, `logs`, `backups`, `cache`, `private`, `vendor`, `install/*.php`, `.git`, Sicherungsendungen (`.bak`, `.old`, `.orig` …), Paket-Metadaten, ausführbare Endungen und versteckte Dateien in `uploads/`, `uploads/member` und `uploads/import`. Eigene `.htaccess` in `config`, `logs`, `backups`, `private`, `uploads`. nginx-Beispiel in `DOC/INSTALLATION.md` nennt dieselben Verzeichnisse samt `install`, Sicherungsendungen und versteckten Dateien. | nginx nicht laufend geprüft. |
| 18.2 Informationsabfluss | ja (Teil) | 997 von 1 001 PHP-Dateien (ohne `vendor`, `assets`, Laufzeitordner) beginnen mit dem `ABSPATH`-Schutz; die Übrigen sind die Einstiegsdateien `index.php` und `cron.php` sowie zwei reine Klassendateien (`CommunityAccess.php`, `TopicService.php`); fünf Weiterleitungsdateien `admin/logs/*.php` laden Ziele, die selbst geschützt sind. Kein `phpinfo()` im Code; `display_errors` nur im Debug-Modus (`SettingsModule.php:881–887`), Statusprüfung warnt (`StatusService.php:314`). Siehe AP-09 für das Release-Paket. | Versionsangaben in öffentlich lesbaren Dateien (INFO-2). |
| 18.3 `cron.php`, `update.php` | ja | `cron.php`: Konsole oder Geheimnis, Kopf vor Parameter (`cron.php:78–91`); `update.php`: Konsole oder Administrator mit Recht `manage_settings` und CSRF-Token (`update.php:29–63`). | – |
| 18.4 Sicherung, Wiederherstellung | ja, mit Befunden (Nachtrag 08.12.2026) | Praktischer Durchlauf `TESTS/backup-restore/run.php` (111 Prüfungen, eigene PHP-Prozesse je Request über `harness.php`): Neuinstallation über `SchemaManager::getSchemaQueries()`, Testdaten mit Umlauten, Emoji, NULL, allen 256 Bytewerten, 2 MB Text, Zeitstempeln an der Zeitumstellung, generierten Spalten, Fremdschlüssel, Spaltennamen mit Apostroph, Anführungszeichen, Semikolon, Backtick und Backslash, Tabelle `cms_br-extra`. `createStandaloneDatabaseBackup()` und `createFullBackup()` ohne und mit Verschlüsselung (`.enc` mit `CMSENC2`-Kopf, kein Klartext daneben). `validateBackup(…, true)`: SHA-256, Entschlüsselung, Dry-Run in temporärer Datenbank. `restoreBackup()` in eine leere Datenbank, in eine Datenbank mit Sitzungszone `+02:00`, nach Datenänderung, mit Dateien (uploads/themes/plugins byte-gleich) und aus einer Offsite-Kopie: alle Tabellen gleich. Abgelehnt ohne Änderung am Ziel und ohne Snapshot: gekipptes Bit, gekürzter Dump, fehlendes Manifest, fehlender Dump, verschlüsselte Datei gegen Klartext getauscht, verschlüsselte Datei verändert mit nachgerechneter Prüfsumme (Authentifizierung), Datei-Archiv mit Pfad nach außen oder in `core/` (Prüfsummen passend), fremder Schlüssel. Gekürzte Altformat-Dumps ohne Prüfsumme: Rückfall auf den Snapshot (TMP-AP18-3). Ablage: `CMS_BACKUP_PATH` außerhalb des Webroots wird erkannt, Standardpfad als „im Webroot“ gemeldet, Root ohne Rechte für andere, `.htaccess` mit `Require all denied`. Löschen nur eigener Backups im Root. Offsite: nur verschlüsselte Objekte, Klartext-Backup abgelehnt, Aufbewahrung siehe `TESTS/s3-backup`. Befunde TMP-AP18-2 bis TMP-AP18-4. | Echtes S3-kompatibles Ziel nicht angebunden (Vorgehen: MinIO-Container als Ziel, `backup-settings` mit `allow_private_host`, Upload, Objekte löschen lassen, Wiederherstellung aus heruntergeladenen Objekten wie in der Suite). Update-Rückfall: AP-09.3 (offen). Namen sind Zeitstempel (INFO-3). |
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

### TMP-AP18-2 · Wiederherstellung verschiebt alle Zeitstempel bei anderer Sitzungszone (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Services/BackupService.php:321–385` (Stand vor der Korrektur, `writeDatabaseDumpToWriter()`), Sitzungszone aus `date('P')` in `CMS/core/Database.php:104–111`.
- **Ablauf:** Der Dump las `TIMESTAMP`-Spalten in der Sitzungszone des Requests und schrieb sie ohne Zonenangabe. Die Wiederherstellung las sie in der Sitzungszone des wiederherstellenden Requests. Gemessen: Backup mit Europe/Berlin im Dezember (`+01:00`), Wiederherstellung mit `+02:00` (Sommerzeit oder Server in anderer Zone, z. B. Europe/Helsinki): `cms_users.created_at`/`last_login`, `cms_posts.created_at`/`published_at` und alle übrigen `TIMESTAMP`-Werte lagen eine Stunde früher. `DATETIME` war nicht betroffen.
- **Auswirkung:** Stille Verfälschung nach jeder Wiederherstellung über die Zeitumstellung hinweg oder nach einem Umzug: Veröffentlichungszeitpunkte, Sitzungs- und Sperrabläufe, Protokollzeiten. Kein Zugriff auf Daten.
- **Korrektur:** Der Dump liest in UTC (`SET time_zone = '+00:00'` auf der Sitzung, danach zurückgesetzt) und schreibt `SET time_zone = '+00:00';` in den Kopf (`BackupService.php:324–335`, `:347`). Ältere Dumps ohne die Zeile werden wie bisher eingespielt.
- **Regression:** `TESTS/backup-restore/run.php` („Wiederherstellung mit anderer Sitzungszone“, Kopfzeile im Dump). Ohne die Korrektur zwei Fehlschläge (Zeilen von `cms_posts`, `cms_users` weichen ab). **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP18-3 · Gescheiterte Wiederherstellung hinterlässt einen Teil-Restore (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Services/BackupService.php:1076` (Stand vor der Korrektur, `restoreBackup()`), `:1538–1597` (`executeSqlStreamOnConnection()`).
- **Ablauf:** Der Dump wird Anweisung für Anweisung auf der Live-Verbindung ausgeführt (`DROP TABLE`, `CREATE TABLE`, `INSERT` je Tabelle). Scheiterte eine Anweisung, brach `restoreBackup()` ab; der vorher angelegte Rollback-Snapshot wurde nicht eingespielt. Gemessen mit einem Altformat-Dump (`database_*.sql`, ohne Manifest und Prüfsumme), mitten in `INSERT INTO cms_posts` gekürzt: Tabellen bis `cms_br_data` auf dem Stand des Backups, `cms_posts` leer, alle folgenden auf dem alten Stand. War der Dump genau an einer Anweisungsgrenze gekürzt, meldete die Wiederherstellung sogar Erfolg. Denselben Teil-Restore lösten Sonderzeichen in Bezeichnern aus (TMP-AP18-4).
- **Auswirkung:** Datenverlust und inkonsistente Datenbank im Wiederherstellungsfall; der Betreiber musste den Snapshot erkennen und selbst einspielen.
- **Korrektur:** Scheitert das Einspielen, spielt `restoreBackup()` den Snapshot sofort zurück (`rollbackFailedDatabaseRestore()`, `BackupService.php:1132–1137`, `:1161–1194`) und meldet Ursache und Snapshot. Scheitert auch der Rückfall, nennt die Meldung den Snapshot. Ein Dump mit der Kopfzeile des CMS muss mit `SET FOREIGN_KEY_CHECKS=1` enden und darf nicht in einer Zeichenkette enden, sonst gilt er als gekürzt (`:1648–1657`). Der Trockenlauf meldet einen Dump, der sich nicht einspielen lässt, als „Blockiert“ statt als Warnung (`:1617`). Nach der Wiederherstellung gelten wieder Zeitzone, `sql_mode` und Fremdschlüsselprüfung der Sitzung; vorher blieb der Rest des Requests im nicht strikten Modus (`:414–441`, `:1440–1453`).
- **Regression:** `TESTS/backup-restore/run.php` (Altformat an einer Anweisungsgrenze und mitten in einer Anweisung gekürzt, Ziel unverändert, Dry-Run blockiert, Sitzung unverändert), `TESTS/security/backup-restore-sql.php` (ohne Datenbank). Gegenprobe je Teilkorrektur: Rückfall entfernt drei Fehlschläge, Abschlusszeile drei, Dry-Run-Status einer, Sitzung einer. **Status:** umgesetzt. **Konfidenz:** hoch.
- **Grenze:** Tabellen, die nur das gescheiterte Backup kannte, bleiben nach dem Rückfall bestehen. Backups mit Manifest prüft die SHA-256 schon vor dem Snapshot; dort greift der Rückfall nur bei Fehlern des Zielservers (z. B. zu kleines `max_allowed_packet`).

### TMP-AP18-4 · Sonderzeichen in Bezeichnern: Restore bricht ab, Tabellen fehlen im Backup (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/BackupService.php:333` und `:1538–1597` (Stand vor der Korrektur).
- **Ablauf:** (a) Die Zerlegung an Semikolons kannte nur `'` und `"`. Ein Spaltenname wie `` `it's` `` öffnete eine vermeintliche Zeichenkette, die nächsten Anweisungen verschmolzen; gemessen: Fehler 1064 bei `semi;colon` nach dem Neuanlegen von `cms_br_data` (Tabelle danach leer, Teil-Restore wie TMP-AP18-3). Der Dry-Run meldete das nur als Warnung. (b) Tabellen mit anderen Zeichen als `A–Z a–z 0–9 _` (z. B. `cms_br-extra`) übersprang der Dump ohne Hinweis.
- **Auswirkung:** Plugin-Tabellen mit solchen Namen fehlen in jeder Sicherung; ein Backup mit solchen Spalten ließ sich nicht wiederherstellen. Der Kern selbst verwendet keine solchen Bezeichner.
- **Korrektur:** Die Zerlegung beachtet `Backticks` (`BackupService.php:1665–1746`); jeder Tabellenname wird gequotet gesichert, der Kommentar `-- Table:` nennt ihn gequotet und ohne Zeilenumbruch (`:352–365`).
- **Regression:** `TESTS/backup-restore/run.php` (Spalten und Tabelle mit Sonderzeichen im Vergleich), `TESTS/security/backup-restore-sql.php`. Ohne Backtick-Behandlung 23 Fehlschläge, mit altem Namensfilter zehn. **Status:** umgesetzt. **Konfidenz:** hoch.

## Hinweise ohne Änderung

- **INFO-3 (Nachtrag 08.12.2026):** Backup-Namen bestehen aus dem Zeitstempel (`database_backup_JJJJ-MM-TT_HH-MM-SS`) und sind damit erratbar. Schutz bieten Ablage außerhalb des Webroots (`CMS_BACKUP_PATH`, Admin-Hinweis bei Ablage im Webroot), die Sperre in `.htaccess` und im nginx-Beispiel (18.1) sowie die Verschlüsselung. Ein Zufallsanteil im Namen wäre eine zusätzliche Schicht für Server ohne diese Sperre.
- **INFO-4 (Nachtrag 08.12.2026):** Die SHA-256 im Manifest liegt neben der Datei und erkennt Beschädigung, nicht absichtliche Änderung durch jemanden mit Schreibrecht im Backup-Verzeichnis. Gegen Manipulation schützt nur die Verschlüsselung (gemessen: veränderte `.enc`-Datei mit nachgerechneter Prüfsumme scheitert an der Authentifizierung).
- **INFO-5 (Nachtrag 08.12.2026):** Lokal gibt es keine automatische Aufbewahrung; jede Wiederherstellung legt ein volles Snapshot-Backup an. Offsite gilt „letzte N / nicht älter als D Tage“ (`TESTS/s3-backup`). Die Protokollzeile `backup_log_*` schreibt der Dienst nach dem Dump; deshalb meldet der Dry-Run für das jüngste Backup bei `settings` immer eine Abweichung um eine Zeile, und nach einer Wiederherstellung fehlt der Protokolleintrag des Snapshots. Views, Trigger und Routinen sind nicht Teil des Dumps (der Kern verwendet keine). Die Datenbank wird vor den Dateien wiederhergestellt; scheitert danach der Datei-Teil (Archiv und Speicherplatz sind vorher geprüft), bleibt die Datenbank auf dem neuen Stand.
- **INFO-2:** `update.json`, `LICENSE`, `lang/*.yaml` und `themes/*/theme.json` sind öffentlich lesbar; `update.json` und `theme.json` nennen die Version. Für ein quelloffenes CMS mit öffentlichem Update-Kanal vertretbar.
- **INFO-1:** Die Mindestversion steht an drei Stellen. `config.php` kann nicht `Version::MIN_PHP` lesen, weil es vor dem Autoloader und der PHP-Version-Prüfung läuft; die Schutzprüfung ersetzt den fehlenden Zusammenhang.

## Testlauf und Übergabe

Skriptsuchen; Gesamtlauf aller Suiten grün.

Nachtrag 08.12.2026: PHP 8.3.6 CLI unter Linux, MariaDB 10.11.14 als eigene Instanz. `backup-restore` 111 bestanden (ohne die Korrekturen 21 Fehlschläge; jede Teilkorrektur einzeln zurückgenommen macht die Suite rot), `security` mit `backup-restore-sql.php` grün (gegen den alten `BackupService` fünf Fehlschläge), `s3-backup` und `release-4.1.0` grün. Ohne `CMS_TEST_DB_HOST` überspringt sich `backup-restore` mit Hinweis.

**Offen:** 18.4 nur noch für ein echtes S3-kompatibles Ziel (Vorgehen in der Matrix) und den Update-Rückfall (AP-09.3); 18.5; nginx gegen einen laufenden Server.
