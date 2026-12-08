# 365CMS 4.3: Spezifikation Zentrale CLI (V43-01)

> **Stand:** 2026-12-08 | **Ausgangsbasis:** 4.2.0 / Schema v27 | **Ziel:** 4.3.0 | **Status:** Spezifikation freigegeben, Umsetzung offen
> **Ersetzt:** Abschnitt 6a der historischen [v4.1-Spezifikation](../v4.1/06-CLI-ALERTING.md)
> **Abhängig von:** [SPEC-WORKER.md](SPEC-WORKER.md) (Preflight, Sperren, Ergebnisobjekt) · **Entscheidungen:** [DECISIONS.md](DECISIONS.md) D43-01 … D43-03

## English (summary)

`CMS/cli.php` is a dependency-free console runner for maintenance tasks. It refuses every non-CLI SAPI with an
empty 404, boots like `cron.php` (config, autoloader, database; no session, no theme), runs one command per call and
reports text or JSON with fixed exit codes. Write commands share locks, preflight and result objects with cron and the
admin UI, are written to the audit log with source `cli` and the OS user, and destructive ones need `--yes`.
Passwords are only read from STDIN. Plugins add namespaced commands through the `cms_cli_commands` filter.

## Deutsch

### 1. Abgleich mit dem 4.2.0-Code

Die Spezifikation aus 4.1 wurde gegen den Stand `main` nach `12701b8` geprüft. Korrekturen gegenüber 6a:

| Punkt in 6a | Ist-Stand 4.2.0 | Folge für 4.3 |
|---|---|---|
| „sonst 404 (wie `cron.php`)“ | `cron.php` erlaubt den Web-Aufruf mit Token (`X-CMS-Cron-Token`, Abfrageparameter `token`) | `cli.php` hat **keinen** Web-Modus; nur der leere 404 gilt |
| `.htaccess` sperrt den Webzugriff | `CMS/.htaccess` sperrt `install/*.php`, aber keine Einstiegsdateien im Wurzelordner | neue Regel `RewriteRule ^cli\.php$ - [R=404,L]`; nginx-Beispiel in `DOC/INSTALLATION.md` ergänzen |
| Sperren | `CronRunnerService` nutzt `cache/.cron-run.lock` und `cache/.cron-mail.lock` mit `flock(LOCK_EX|LOCK_NB)` | gleiche Dateien, gemeinsamer Dienst `OperationLock` ([SPEC-WORKER §3](SPEC-WORKER.md#3-sperren)) |
| Update-Sperre | `cron.php` prüft `cache/.update.lock` vor dem Laden des Core und endet in der CLI mit Exitcode 75 | `cli.php` übernimmt denselben Vorspann unverändert |
| `system:health` | Bausteine vorhanden: `StatusService::getFullStatus()`, `EnvironmentInfoService`, `DatabaseUpdateRunner::getStatus()`/`missingSchemaElements()`, `BackupService::getBackupOverview()`, `MailQueueService::getStats()`, `AdminNoticeService` | kein neuer Prüfcode, nur Zusammenführung und Ampel |
| Audit | `AuditLogger::log()` liest den Benutzer aus `$_SESSION` | CLI-Aufrufe setzen `user_id = NULL` und übergeben `source=cli` und den OS-Benutzer in `metadata` |

### 2. Aufruf und Bootstrap

```text
php CMS/cli.php <befehl> [argumente] [--option=wert] [--json] [--quiet] [--no-ansi] [--yes] [--time-limit=<s>]
php CMS/cli.php list
php CMS/cli.php help <befehl>
```

Ablauf in `cli.php`:

1. `PHP_SAPI !== 'cli'` → `http_response_code(404)`, keine Ausgabe, `exit`.
2. Update-Sperre wie in `cron.php` (Zeilen 4–36) → Exitcode 75, Meldung auf STDERR.
3. `define('CMS_CLI_RUNNING', true)`, `config.php`, Autoloader, Datenbank. Keine Sitzung (`session_start` wird nicht
   aufgerufen), kein Theme, kein Router, keine Ausgabepufferung über den Befehl hinaus.
4. Ausführender OS-Benutzer prüfen (D43-02): `root` (EUID 0) wird abgelehnt (Exitcode 77), außer mit
   `--allow-root`. Weicht die EUID vom Besitzer von `config.php` ab, erscheint eine Warnung, weil neu angelegte
   Dateien (Cache, Backups) sonst dem falschen Benutzer gehören.
5. `CMS\Cli\Application::run($argv)` parst, löst den Befehl auf, prüft den Preflight des Befehls und führt aus.

### 3. Ausgabe und Exitcodes

| Code | Bedeutung | Beispiel |
|---|---|---|
| 0 | Erfolg | Befehl vollständig ausgeführt; `system:health` grün |
| 1 | Fehler | Teilschritt fehlgeschlagen, Ausnahme, Dienst meldet `success=false` |
| 2 | Benutzungsfehler | unbekannter Befehl, fehlende Pflichtoption, ungültiger Wert, destruktiver Befehl ohne `--yes` im nicht interaktiven Lauf |
| 3 | Warnung | nur Lesebefehle mit Ampel (`system:health`, `schema:status`, `queue:status`): gelb |
| 69 | Dienst nicht verfügbar | Datenbank nicht erreichbar, Pflicht-Erweiterung fehlt (`EX_UNAVAILABLE`) |
| 75 | vorübergehend blockiert | Update läuft, Sperre einer anderen Ausführung aktiv (`EX_TEMPFAIL`, wie `cron.php`) |
| 77 | nicht erlaubt | Ausführung als `root` ohne `--allow-root`, Plugin-Befehl ohne Freigabe (`EX_NOPERM`) |

Text ist die Vorgabe; `--json` schreibt **genau ein** JSON-Objekt auf STDOUT, Diagnose geht immer auf STDERR.

```json
{
  "ok": true,
  "command": "backup:create",
  "status": "ok",
  "exit_code": 0,
  "version": "4.3.0",
  "duration_ms": 1834,
  "data": {},
  "warnings": [],
  "errors": [{ "code": "lock_active", "message": "…" }]
}
```

`status` ist der Wert aus dem gemeinsamen Ergebnisobjekt (`ok`, `warning`, `error`, `skipped`, `locked`,
`unavailable`, [SPEC-WORKER §2](SPEC-WORKER.md#2-ergebnisobjekt)). `--quiet` unterdrückt Text auf STDOUT, nicht den
Exitcode. Farben nur, wenn STDOUT ein Terminal ist und `--no-ansi` fehlt.

### 4. Befehle 4.3.0

`S` = schreibt (Audit-Eintrag), `D` = destruktiv (`--yes` oder interaktive Bestätigung), `L` = Sperre.

| Befehl | Art | Dienst (vorhanden) | Hinweise |
|---|---|---|---|
| `list`, `help <befehl>`, `version` | – | – | `version` nennt Core-Version, Schema, PHP |
| `system:health [--section=php,db,schema,fs,cron,mail,backup,offsite,disk,update,alerts,performance]` | – | `StatusService`, `EnvironmentInfoService`, `DatabaseUpdateRunner::getStatus()`, `BackupService::getBackupOverview()`, `MailQueueService::getStats()`, `OffsiteBackupService::statusMap()`, `CronRunnerService` (letzter Lauf) | Ampel je Abschnitt; Exit 0/3/1. Erfüllt V43-07. `performance` liest nur vorhandene Messwerte (V43-08) |
| `schema:status` | – | `DatabaseUpdateRunner::getStatus()`, `missingSchemaElements()` | Exit 3, wenn ein Update aussteht |
| `schema:update [--yes]` | S, D, L `schema-update` | `DatabaseUpdateRunner::run()` | verlangt vorheriges Datenbank-Backup oder `--skip-backup --yes` |
| `cache:clear [--assets] [--opcache] [--all]` | S | `CacheManager::clearAll()`, `CacheManager::bumpSiteContentVersion()`, `OpcacheWarmupService` | OPcache der CLI ist nicht der OPcache des Webservers: `--opcache` erzeugt nur die Markierung für `maybeWarmAfterDeploy()` und meldet das |
| `cron:run [--task=all\|hourly\|daily\|mail\|<hook>] [--limit=1..100] [--force]` | S, L `cron-run`/`cron-mail` | `CronRunnerService::run()` mit `source=cli` | gleiche Normalisierung wie `cron.php`; `lock_active` → Exit 75 |
| `queue:status` | – | `MailQueueService::getStats()`, `getDiagnosticsData()` | älteste ausstehende Nachricht, Fehlversuche |
| `queue:work [--limit=] [--force]` | S, L `cron-mail` | `MailQueueService::processDueJobs($limit, 'cli', $force)` | |
| `queue:release-stale [--timeout=900]` | S | `MailQueueService::releaseStaleProcessingJobs()` | |
| `search:reindex [--index=<name>]` | S, L `search-reindex` | `SearchService::rebuildAllIndices()` bzw. `buildIndex()` | |
| `backup:create [--type=full\|database] [--offsite]` | S, L `backup` | `BackupService::createFullBackup()` / `createStandaloneDatabaseBackup()`, `OffsiteBackupService::uploadBackup()` | |
| `backup:list [--limit=20]` | – | `BackupService::listBackups()` | nur Namen, Größe, Zeit, Verschlüsselung, Offsite-Status |
| `backup:verify <name> [--restore-dry-run]` | – | `BackupService::validateBackup()` | **kein** `backup:restore` in 4.3 (D43-01) |
| `retention:run [--rule=<key>] [--dry-run]` | S, L `retention` | `DataRetentionService::run()`, `runRule()`, `dryRun()` | |
| `user:create --username= --email= --role= --password-stdin` | S | `UserService::createUser()` | Passwortrichtlinie gilt; Rolle `admin` nur mit `--yes` |
| `user:reset-password --user=<id\|name\|mail> (--password-stdin \| --send-link)` | S, D | `UserService::updateUser()` bzw. Zurücksetzen-Mail | beendet alle Sitzungen und API-Tokens wie der Web-Weg |
| `alerts:list [--open]`, `alerts:test [--channel=mail\|webhook\|admin]`, `alerts:resolve <key>` | `alerts:test`/`resolve` S | `AlertService` ([SPEC-ALERTING](SPEC-ALERTING.md)) | |

Bewusst **nicht** in 4.3: Restore, Benutzer löschen, Plugin/Theme installieren, Core-Update ausführen, beliebiges SQL,
Einstellungen schreiben. Diese Befehle brauchen ein eigenes Bestätigungs- und Rückfallkonzept und werden erst nach
Betriebserfahrung mit 4.3 bewertet.

### 5. Sicherheit

- **Kein Web-Weg:** SAPI-Prüfung in der ersten Zeile, zusätzlich Webserver-Regel. Test ruft `cli.php` über
  `php-cgi`-Umgebung (`PHP_SAPI` simuliert) bzw. prüft den Quelltext auf die Prüfung vor jedem `require`.
- **Passwörter** nie als Argument oder Umgebungsvariable (Prozessliste, Shell-History, `/proc/<pid>/environ`).
  `--password-stdin` liest eine Zeile von STDIN, bei Terminal ohne Echo (`stty -echo`, sonst Hinweis). D43-03.
- **Bestätigung:** `D`-Befehle fragen im Terminal „ja/nein“; ohne Terminal und ohne `--yes` Exitcode 2.
- **Audit:** jeder `S`-Befehl schreibt `AuditLogger::log('system', 'cli.<befehl>', …, metadata: {source: 'cli', os_user,
  args_redacted, status, exit_code})`. Werte von Optionen mit Namen auf `password|secret|token|key` werden als `***`
  protokolliert.
- **Ausgabe ohne Geheimnisse:** JSON und Text laufen durch denselben Redaktor wie Alerts
  ([SPEC-ALERTING §6](SPEC-ALERTING.md#6-redaktion)); Backup-Pfade nur relativ zur Backup-Wurzel.
- **Plugins:** Filter `cms_cli_commands` liefert `name => ['description' => string, 'handler' => callable, 'writes' =>
  bool, 'destructive' => bool]`. Namen müssen `<plugin-slug>:<befehl>` sein; Core-Namensräume (`system`, `schema`,
  `cache`, `cron`, `queue`, `search`, `backup`, `retention`, `user`, `alerts`) sind reserviert. Ein Plugin-Befehl, der
  einen Core-Namen setzt, wird verworfen und protokolliert. Plugin-Code läuft wie im Web mit Kernrechten (bekannte
  Vertrauensgrenze aus AP-09).

### 6. Klassen und Dateien

| Datei | Inhalt |
|---|---|
| `CMS/cli.php` | Vorspann (SAPI, Update-Sperre), Bootstrap, Übergabe an `Application` |
| `CMS/core/Cli/Application.php` | Registry, Auflösung, Preflight, Ausgabe, Exitcode |
| `CMS/core/Cli/Input.php` | Parser für Argumente, `--opt=wert`, `--flag`, `--`; keine Kurzoptionen außer `-h`, `-q` |
| `CMS/core/Cli/Output.php` | Text/JSON, STDERR, Farben, Tabellen |
| `CMS/core/Cli/Command.php` | Schnittstelle `name()`, `description()`, `options()`, `writes()`, `destructive()`, `lock()`, `preflight()`, `execute(Input): OperationResult` |
| `CMS/core/Cli/Commands/*.php` | je Befehlsgruppe eine Klasse |
| `CMS/.htaccess`, `DOC/INSTALLATION.md` | Sperre für `cli.php` |

Keine Bibliothek (`symfony/console` o. Ä.): Der Umfang ist kleiner als die Abhängigkeit, und `CMS/vendor/` soll nicht
wachsen (siehe [../v4.1/REFERENCES.md](../v4.1/REFERENCES.md)).

### 7. Abnahme

Siehe [TEST-PLAN.md](TEST-PLAN.md) §2 und [ROADMAP.md](ROADMAP.md) Release-Gates. Kurzform: Parser- und
Exitcode-Tests, Web-SAPI-Sperre, jeder Befehl mit Ersatzdiensten, `--password-stdin`, JSON-Schema von
`system:health`, Audit-Eintrag je Schreibbefehl, Ablehnung von Core-Namen durch Plugins.
