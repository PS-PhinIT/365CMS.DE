# 365CMS 4.3: Konsole (`CMS/cli.php`)

> **Stand:** 2026-12-07 | **Katalog:** V43-01, V43-03, V43-05 | **Ersetzt:** Abschnitt 6a in [../v4.1/06-CLI-ALERTING.md](../v4.1/06-CLI-ALERTING.md) | **Status:** Spezifikation, Freigabe über [D43-01 bis D43-03](DECISIONS.md) | **Ausgeliefert:** 4.3.0 (14.12.2026)

## Aufruf

```bash
php CMS/cli.php <befehl> [argumente] [--option=wert] [--json] [--quiet] [--yes] [--no-plugins] [--allow-root]
```

```bash
php CMS/cli.php help [befehl]
```

| Regel | Festlegung |
|---|---|
| SAPI | nur `cli`; sonst 404 ohne Inhalt, noch vor dem Laden der Konfiguration |
| Webzugriff | `.htaccess` (in der bestehenden Sperrregel für `config.php`) und das nginx-Beispiel sperren `cli.php` zusätzlich. `cron.php` und `update.php` bleiben im Web erreichbar, weil sie dort Token bzw. Admin-Anmeldung prüfen ([SECURITY-PRIVACY.md](SECURITY-PRIVACY.md)) |
| Benutzer | Abbruch mit Exit 4, wenn der Prozess als root läuft (Dateien gehörten danach root und wären für PHP-FPM nicht schreibbar); `--allow-root` übergeht das bewusst |
| Arbeitsverzeichnis | beliebig; Pfade werden relativ zu `ABSPATH` aufgelöst |
| Zeichensatz | UTF-8; keine Farben, wenn STDOUT kein Terminal ist oder `NO_COLOR` gesetzt ist |
| Zeitlimit | keines (wie `cron.php` in der CLI); lange Befehle prüfen ihr eigenes Budget über `--max-seconds` |

## Globale Optionen

| Option | Wirkung |
|---|---|
| `--json` | genau ein JSON-Objekt auf STDOUT (Schema unten); Fortschritt und Hinweise nur auf STDERR |
| `--quiet` | keine Textausgabe bei Erfolg; Fehler weiter auf STDERR |
| `--yes` | bestätigt zerstörende Befehle ohne Rückfrage (für Automatisierung); ohne Terminal und ohne `--yes` endet ein solcher Befehl mit Exit 2 |
| `--no-plugins` | lädt keine Plugins (Konstante `CMS_CLI_NO_PLUGINS`); Plugin-Befehle stehen dann nicht zur Verfügung |
| `--allow-root` | erlaubt den Lauf als root |
| `--help`, `-h` | Hilfe zum Befehl, Exit 0 |
| `--version` | `365CMS <Version> (Schema <v>)`, Exit 0 |

Unbekannte Optionen sind ein Benutzungsfehler (Exit 2). Optionen werden als `--name=wert` oder `--name wert`
angenommen; Kurzformen gibt es nur für `-h`.

## Exitcodes

| Code | Status (`status` im JSON) | Bedeutung |
|---|---|---|
| 0 | `ok` | erfolgreich (auch mit Warnungen) |
| 1 | `error` | Ausführung fehlgeschlagen |
| 2 | `usage` | unbekannter Befehl, falsche Option, fehlende Bestätigung |
| 3 | `blocked` | Vorprüfung verweigert den Lauf (Speicher, Erweiterung, Schema, Wartung) |
| 4 | `denied` | Lauf als root ohne `--allow-root`, Plugin-Befehl ohne geladene Plugins |
| 75 | `busy` | Sperre belegt oder Core-Update läuft; später erneut versuchen (wie `cron.php`, `EX_TEMPFAIL`) |

`status` und `check` geben zusätzlich 0/1/2 als Ampel aus, wenn `--exit-on=warning|error` gesetzt ist (für
Monitoring-Agenten): 0 grün, 1 gelb, 2 rot. Ohne die Option gilt die Tabelle.

## JSON-Ausgabe

```json
{
  "command": "backup:create",
  "status": "ok",
  "exit_code": 0,
  "message": "Vollsicherung erstellt.",
  "data": {"name": "backup_2026-12-07_031500", "size_bytes": 48211234, "offsite": "pending"},
  "warnings": [],
  "errors": [],
  "duration_ms": 18234,
  "cms_version": "4.3.0",
  "schema_version": "v28"
}
```

- `errors[]` enthält Objekte `{"code": "...", "message": "..."}`; Codes sind stabil (z. B. `lock_active`,
  `disk_low`, `schema_pending`, `invalid_option`).
- Kein Feld enthält Secrets, Tokens, Passwörter, vollständige Pfade außerhalb der Installation oder
  personenbezogene Inhalte; alle `data`-Werte laufen durch `Redactor` ([SECURITY-PRIVACY.md](SECURITY-PRIVACY.md)).
- Das Schema ist versioniert (`"format": 1` als Erweiterung erlaubt); Felder werden nur ergänzt, nie umbenannt.

## Befehle

Spalte „Art“: **L** = nur lesend, **S** = schreibend (Audit, Sperre, Vorprüfung), **Z** = zerstörend (zusätzlich
Bestätigung). Spalte „Welle“ verweist auf den [Umsetzungsplan](IMPLEMENTATION-PLAN.md).

### Betrieb und Diagnose

| Befehl | Art | Optionen | Dienst (4.2.0) | Welle |
|---|---|---|---|---|
| `status` | L | `--exit-on=` | Version, Schema (`DatabaseUpdateRunner::getStatus`), Wartung (`maintenance_mode`), Update-Sperre, Cron (`cron.last_run_at/_status/_task`), Warteschlange (`MailQueueService::getStats` + ältester offener Eintrag), letzte Sicherung (`BackupService::listBackups`), Offsite (`OffsiteBackupService::statusMap`), Speicher, offene Alarme | W2.1 |
| `check` | L | `--exit-on=` | `Preflight::run('general')`: PHP, Erweiterungen (`UpdateService::getSystemRequirements`), Schreibrechte, Speicher (1 GB Minimum, 2 GB Warnung), Schema | W2.1 |
| `diagnose` | L | `--output=<datei>` | redigierter Diagnosebericht (Inhalt wie *Systeminfo → Diagnosebericht exportieren*), ohne Secrets | W2.1 |
| `maintenance:on` / `maintenance:off` | S | `--message=` | `AdminToolbarService::setMaintenance` | W2.1 |

### Cache, Suche, Sitemap

| Befehl | Art | Optionen | Dienst | Welle |
|---|---|---|---|---|
| `cache:clear` | S | `--scope=all\|pages\|assets` | `CacheManager::clear()` bzw. `clearAll()` ohne OPcache | W2.1 |
| `cache:opcache-reset` | S | – | setzt eine Reset-Marke (`cache/locks/opcache-reset.request`), die der nächste Web-Request ausführt; siehe Hinweis | W2.1 |
| `search:reindex` | S | `--max-seconds=` | `SearchIndexService::startRebuild` + `step` in einer Schleife, Fortschritt auf STDERR | W2.3 |
| `sitemap:regenerate` | S | – | wie `SeoSuiteModule` `regenerate_sitemap` | W2.3 |

**Hinweis OPcache:** Die Konsole hat einen eigenen OPcache. `opcache_reset()` in der CLI leert nicht den Cache von
PHP-FPM oder mod_php. Deshalb setzt `cache:opcache-reset` nur eine Marke; `Bootstrap` prüft sie im Web-Modus,
führt `opcache_reset()` einmal aus und löscht die Marke. `status` zeigt eine noch nicht abgeholte Marke an.

### Cron und Warteschlangen

| Befehl | Art | Optionen | Dienst | Welle |
|---|---|---|---|---|
| `cron:run` | S | `--task=all\|mail-queue\|hourly\|daily\|feeds\|cms_cron_*`, `--limit=1..100`, `--force` | `CronRunnerService::run([…, 'mode' => 'cli', 'source' => 'cli.php'])` | W2.1 |
| `cron:status` | L | – | Zeitpläne, letzte Läufe, nächste Fälligkeit | W2.1 |
| `queue:status` | L | – | Zählung je Status, ältester offener Eintrag (`MIN(created_at)` bei `pending`), vergiftete Einträge | W2.1 |
| `queue:run` | S | `--limit=` | `MailQueueService::processDueJobs($limit, 'cli', false)` unter derselben Sperre wie Cron | W2.1 |
| `queue:release-stale` | S | – | `MailQueueService::releaseStaleProcessingJobs` | W2.1 |
| `webhooks:deliver` | S | `--max-seconds=` | `WebhookService::deliverDue` | W2.3 |

### Datenbank und Update

| Befehl | Art | Optionen | Dienst | Welle |
|---|---|---|---|---|
| `schema:status` | L | – | `DatabaseUpdateRunner::getStatus` | W2.2 |
| `schema:update` | S | `--backup` | `DatabaseUpdateRunner::run` unter Sperre `schema`, mit Audit; `--backup` legt vorher eine Datenbanksicherung an | W2.2 |
| `update:check` | L | – | `UpdateService::checkCoreUpdates` (Flag `critical`) | W2.2 |
| `update:preflight` | L | – | gemeinsame Update-Vorprüfung `Preflight::run('update')` und `Preflight::component('core', …)` wie die Admin-Seite (seit W1.3) | W2.2 |

Die Installation eines Core-Updates über die Konsole ist **nicht** Teil von 4.3 ([D43-08](DECISIONS.md#d43-08--update-und-wiederherstellung-über-die-konsole)).

### Sicherung

| Befehl | Art | Optionen | Dienst | Welle |
|---|---|---|---|---|
| `backup:create` | S | `--type=full\|database`, `--offsite` | `BackupService::createFullBackup` / `createStandaloneDatabaseBackup`, danach optional `OffsiteBackupService::uploadBackup` | W2.2 |
| `backup:list` | L | – | `BackupService::listBackups` (Name, Typ, Größe, Alter, Offsite-Status) | W2.2 |
| `backup:verify` | L | `<name>` | `BackupService::validateBackup($name, true)`: Manifest, SHA-256, Entschlüsselbarkeit | W2.2 |
| `backup:offsite-retry` | S | – | `OffsiteBackupService::retryPending` | W2.2 |
| `backup:restore` | Z | `<name>`, `--yes`, `--keep-maintenance`, `--allow-newer` | `BackupService::restoreBackup()` mit Wartungsmodus und vorheriger Rückfallsicherung (beschlossen 14.12.2026, D43-08) | W2.4 |

### Datenschutz und Konten

| Befehl | Art | Optionen | Dienst | Welle |
|---|---|---|---|---|
| `retention:run` | S | `--rule=<schlüssel>`, `--dry-run` | `DataRetentionService::run` / `runRule` / `dryRun` | W2.3 |
| `user:create` | S | `--username=`, `--email=`, `--role=`, `--password-stdin` | `UserService::createUser`; Passwort-Richtlinie über `PasswordPolicyService::validate` | W2.3 |
| `user:reset-password` | S | `--user=<id\|name\|mail>`, `--password-stdin` oder `--send-link` | Passwort setzen (Richtlinie, Verlauf) bzw. Link wie *Passwort vergessen* (`CmsAuthPageService::sendPasswordResetLink`, ohne die Drosselung des öffentlichen Formulars) | W2.3 |
| `user:unlock` | S | `--user=` | Anmeldesperre aufheben (Login-Drosselung) | W2.3 |
| `user:mfa-reset` | Z | `--user=`, `--yes` | MFA eines Kontos zurücksetzen (Notfallzugang); Audit `severity=warning`, Mail an das Konto | W2.3 |

| `community:recount` | S | `--dry-run`, `--forum=<id>` | Antworten-, Beitrags- und Reaktionszähler der Community neu berechnen; Sperre `community-recount`, `--dry-run` zeigt nur Abweichungen (D43-14) | W4.6 |

Passwörter werden nie als Argument angenommen (Prozessliste, Shell-Verlauf). `--password-stdin` liest genau eine
Zeile von STDIN; im Terminal ohne Echo mit Wiederholung. Ein leerer Wert ist ein Benutzungsfehler.

### Alarme

| Befehl | Art | Optionen | Dienst | Welle |
|---|---|---|---|---|
| `alerts:list` | L | `--open`, `--source=`, `--limit=` | `alert_state` wie *Monitoring → Alarme* (umgesetzt W3.6; Feld `alert` statt `alert_key`, weil der JSON-Rahmen Felder mit „key“ redigiert) | W3 |
| `alerts:test` | S | `--channel=mail\|webhook\|admin`, `--severity=` | Testalarm `system.test` über die gewählten Kanäle | W3 |
| `alerts:ack` | S | `<schlüssel>` | bestätigt einen offenen Alarm | W3 |
| `alerts:check` | S | – | führt die Zustandsprüfer aus (Backup-Alter, Warteschlangen-Alter, Cron-Ausfall); läuft sonst stündlich im Cron | W3 |

## Erweiterung durch Plugins

```php
\CMS\Hooks::addFilter('cms_cli_commands', static function (array $commands): array {
    $commands['shop:sync'] = new \MyPlugin\Cli\SyncCommand();
    return $commands;
});
```

- Schlüssel müssen das Muster `^[a-z][a-z0-9-]*:[a-z][a-z0-9-]*$` erfüllen; Core-Namensräume (`status`, `check`,
  `diagnose`, `cache`, `search`, `sitemap`, `cron`, `queue`, `webhooks`, `schema`, `update`, `backup`, `retention`,
  `user`, `alerts`, `maintenance`, `help`) sind reserviert. Kollisionen werden verworfen und auf STDERR gemeldet.
- Werte müssen `CMS\Cli\Command` implementieren. Für Plugin-Befehle gelten dieselben Regeln (Audit, Sperre bei
  `writes() === true`, Bestätigung bei `destructive() === true`).
- Umsetzung (W2.5, `CMS\Cli\PluginCommands`): zusätzlich reserviert sind `cli`, `community`, `core` und `system`;
  Namen höchstens 64 Zeichen. Der Filter beginnt mit `[]` und erhält die vorhandenen Befehle als zweites Argument.
  Die Konsole lädt das CMS für Plugin-Befehle nur, wenn das erste Wort einer sein kann (oder bei `help plugins`),
  und erst nach der root-Sperre. Mit `--no-plugins` endet ein solcher Aufruf mit Exit 4 `plugins_disabled`; ein
  werfender Filter wird gemeldet, die Core-Befehle laufen weiter.

## Audit

Jeder Befehl mit Art S oder Z schreibt genau einen Eintrag über `AuditLogger::log()`:

| Feld | Wert |
|---|---|
| Kategorie | fachlich passend (`system`, `setting`, `user`, …) |
| Aktion | `cli.<befehl>` (z. B. `cli.backup:create`) |
| Schweregrad | `info`; `warning` bei Z-Befehlen und Fehlern |
| `user_id` | leer (kein Web-Konto) |
| Metadaten | `source=cli`, `os_user` (über `posix_getpwuid(posix_geteuid())`, sonst `get_current_user()`), `command`, Optionen ohne Werte sensibler Optionen, `exit_code`, `duration_ms` |

Fehler werden zusätzlich im Kanal `cli` des Loggers festgehalten (`logs/cli-YYYY-MM-DD.log`).

## Nicht in 4.3

- interaktive Menüs, Shell-Vervollständigung, Farbe als Pflicht;
- Fernaufruf (SSH-Aliase, Remote-Ziele) wie bei WP-CLI;
- Core-Update-Installation und Plugin-/Theme-Installation über die Konsole;
- Inhalte anlegen oder ändern (Beiträge, Seiten, Medien).
