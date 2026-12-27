# 365CMS 4.3: Betriebsvertrag für Sperren, Vorprüfung und Laufergebnis

> **Stand:** 2026-12-07 | **Katalog:** V43-03 | **Status:** Spezifikation, Freigabe über [D43-06](DECISIONS.md#d43-06--worker-vertrag) | **Ausgeliefert:** 4.3.0 (14.12.2026)

Ziel: Konsole, Cron und Admin führen dieselbe Arbeit mit denselben Sperren, Vorprüfungen, Zeitbudgets und
Ergebniswerten aus. Heute hat jeder Weg eigene Regeln (siehe [Architektur, Ist-Stand](ARCHITECTURE.md#ist-stand-420)).

## Sperren (`CMS\Ops\JobLock`)

```php
$lock = JobLock::acquire('backup', ttlSeconds: 3600);   // null, wenn belegt
try {
    // Arbeit
} finally {
    $lock?->release();
}
```

| Regel | Festlegung |
|---|---|
| Technik | `flock(LOCK_EX \| LOCK_NB)` auf `cache/locks/<name>.lock`; der Inhalt (JSON) nennt Quelle, PID, Host, Startzeit, Ablauf |
| Freigabe | `release()` oder Prozessende (Betriebssystem gibt `flock` frei); keine verwaisten Sperren nach Absturz |
| Ablauf | `ttlSeconds` dient nur der Anzeige („läuft seit …“) und dem Hinweis `lock_overdue` in `check` (Zeile `lock_running`, seit 4.3.2; seit 4.3.3 zusätzlich der Alarm `ops.lock_overdue:<name>`, Grenze `alerts.lock_overdue_percent`); eine Sperre wird nie per Zeit gebrochen, solange `flock` gehalten wird |
| Netzwerk-Dateisysteme | `flock` ist auf NFS unzuverlässig; `check` meldet `lock_on_network_fs`, wenn das wirksame Sperrverzeichnis (`CMS_LOCK_PATH` oder `cache/locks`) auf NFS oder SMB liegt (`/proc/mounts`), und empfiehlt `CMS_LOCK_PATH` auf lokalem Speicher; dieses Verzeichnis darf nur 365CMS nutzen |
| Belegte Sperre | Konsole Exit 75, Cron Status `lock_active` (wie heute), Admin Meldung „läuft bereits seit …“ |
| Rechte | Verzeichnis `cache/locks/` 0775, Dateien 0660 (seit 4.3.2, vorher 0664), damit Konsole (OS-Benutzer) und PHP-FPM über die Gruppe dieselbe Sperre öffnen können; `check` prüft Gruppenschreibrecht und Gruppe (`lock_permissions`); ein für alle beschreibbares Verzeichnis blockiert seit 4.3.3 (`lock_dir_insecure`, Notausgang `CMS_LOCK_ALLOW_WORLD_WRITABLE`), und jede Aufgabe mit Sperre lehnt es ab; fehlt das wirksame Sperrverzeichnis und lässt sich nicht anlegen, oder ist es nicht beschreibbar, blockiert `check` (Zeile `locks`, Code `lock_dir_unusable`, Exit 3). Symlinks, harte Links und Nicht-Dateien werden als Sperrdatei abgelehnt |

### Sperrnamen

| Name | Nutzer | 4.2.0 | Änderung |
|---|---|---|---|
| `cron` | `CronRunnerService` (alle Tasks außer Mail) | `cache/.cron-run.lock` | Pfad wandert, Verhalten gleich |
| `mail-queue` | Cron, `queue:run`, Admin „Jetzt verarbeiten“ | `cache/.cron-mail.lock`, Admin ohne Sperre | Admin nimmt die Sperre (Fehler 4.2.0) |
| `schema` | `DatabaseUpdateRunner`, `update.php` (seit 4.3.3 auch auf der Konsole mit Vorprüfung), `schema:update`; seit 4.3.3 auch Wiederherstellung, Start-Migration und Reparatur in *System → Diagnose (Datenbank)* | keine | neu |
| `backup` | `BackupService` (Erstellen, Wiederherstellen), Offsite-Wiederholung | keine | neu; Wiederherstellung schließt Erstellen aus |
| `update-install` | `UpdateService::downloadAndInstallUpdate` | `cache/.update-install.lock` | Pfad wandert |
| `search-index` | `search:reindex`, Admin-Neuaufbau | Batch-Job mit `locked_until` | Batch-Job bleibt; Sperre nur für den Konsolen-Durchlauf |
| `retention` | `DataRetentionService::run` | keine | neu |

Für den Übergang liest 4.3 die alten Pfade einmal mit: Ist `cache/.cron-run.lock` von einem 4.2-Prozess belegt,
gilt `cron` als belegt.

Die Wartungssperre `cache/.update.lock` (Core-Tausch, TTL 300 s) bleibt eine eigene Datei, weil `index.php`,
`orders.php` und `cron.php` sie vor jedem Laden prüfen.

## Vorprüfung (`CMS\Ops\Preflight`)

```php
$report = Preflight::run('backup');   // Profil
if ($report->blocked()) { /* Exit 3 / Meldung */ }
```

| Prüfung | Profile | blockiert bei | warnt bei | Quelle 4.2.0 |
|---|---|---|---|---|
| PHP-Version | alle | unter `CMS_MIN_PHP_VERSION` | – | `config.php` |
| Erweiterungen | `general`, `update`, `schema` | Pflicht fehlt | optionale fehlt | `UpdateService::buildExtensionRequirements` |
| Schreibrechte | alle | `cache/`, `logs/`, Ziel des Profils nicht schreibbar (`general`/`update`: auch `backups/`, `assets/`; `backup`: `backups/`) | – | `UpdateService::buildRuntimePathRequirements` |
| Speicher | `backup`, `update`, `schema` | unter 1 GB | unter 2 GB | `UpdateService::getSystemRequirements` |
| Datenbank | alle außer `status` | keine Verbindung | – | `StatusService::checkDatabase` |
| Schema | `general`, `backup` | – | Update ausstehend | `DatabaseUpdateRunner::getStatus` |
| Update-Sperre | alle außer `status` | `cache/.update.lock` gültig | – | `cron.php:7–36` |
| Wartungsmodus | `update` | – | aus (Empfehlung: an), nur `info`: kein Dauerhinweis in der Warnzentrale | Option `maintenance_mode` |
| Sicherung | `schema`; beim Update in `component('core')`, nur wenn ein Core-Update ansteht | – | keine Sicherung oder älter als 24 h | `BackupService::getBackupOverview` |

Umgesetzt in W1.3 (14.12.2026): Die bisher privaten Prüfungen aus `UpdatesModule::getPreflightData()` liegen in
`Preflight::run('update')` und `Preflight::component()`; `UpdateService::getSystemRequirements()` nutzt dieselben
Bausteine. `cli.php update:preflight` (W2.2) ruft dieselben Methoden auf und zeigt damit dasselbe Ergebnis wie die
Admin-Seite. Jede Zeile trägt `key`, `status` (`ok`, `info`, `warning`, `blocked`) und einen festen `code`.

## Laufergebnis (`CMS\Ops\RunResult`)

| Feld | Typ | Bedeutung |
|---|---|---|
| `status` | `ok`, `error`, `blocked`, `busy`, `usage`, `denied` | entspricht den Exitcodes der [Konsole](CLI.md#exitcodes) |
| `code` | string | stabiler Fehler- oder Ergebniscode (`lock_active`, `disk_low`, …) |
| `message` | string | eine Zeile für Menschen, ohne Secrets |
| `data` | array | Fachdaten, redigiert |
| `warnings` | list | Hinweise ohne Abbruch |
| `duration_ms` | int | Laufzeit |

Bestehende Rückgaben (`CronRunnerService::run()` mit `success`/`error_code`, `DatabaseUpdateRunner::run()`,
`BackupService::create*()` mit `success`) bleiben für Aufrufer erhalten; `RunResult::fromLegacy()` übersetzt sie.

## Zeitbudget

| Weg | Regel |
|---|---|
| Web (Admin, Web-Cron) | wie heute `set_time_limit(max(300, aktuell))` und `CronRunnerService::remainingSeconds()`; lange Arbeit über Batch-Jobs |
| Cron (CLI) | ohne PHP-Limit; jede Task prüft `--max-seconds` (Standard: keines) |
| Konsole | `--max-seconds` je Befehl; bei Erreichen sauber beenden, Fortschritt speichern, Exit 0 mit Warnung `budget_exhausted` |

## Fehlerisolierung im Cron

- `cms_cron_hourly` und `cms_cron_daily` laufen seit 4.2.15 über `Hooks::doActionIsolated()`: ein werfender Callback
  wird protokolliert (Kanal `cron`, Hook-Name, Ausnahme-Klasse), die übrigen laufen weiter, der Schritt gilt als
  fehlgeschlagen. 4.3 ergänzt die Callback-Bezeichnung im Log und den Alarm `cron.callback_failed:<hook>`.
- `cron.hourly_last_run`/`cron.daily_last_run` werden weiterhin vor den Callbacks geschrieben (kein Doppellauf bei
  Abbruch), der Status danach.
- Kein automatisches Wiederholen auf Runner-Ebene; Dienste mit eigener Wiederholung (Mail, Webhooks, Offsite)
  behalten sie.

## Abnahme

- Zwei gleichzeitige `cli.php queue:run` und Admin „Jetzt verarbeiten“: genau ein Lauf arbeitet, die anderen melden
  „belegt“; keine Mail doppelt.
- `schema:update` während `update.php` im Web läuft: zweiter Aufruf Exit 75.
- `backup:create` bei 900 MB freiem Speicher: Exit 3, Code `disk_low`, Alarm `disk.low`.
- Abgebrochener Prozess (SIGKILL) hinterlässt keine wirksame Sperre.
