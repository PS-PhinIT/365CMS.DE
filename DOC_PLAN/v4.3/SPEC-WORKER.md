# 365CMS 4.3: Spezifikation Preflight- und Worker-Vertrag (V43-03)

> **Stand:** 2026-12-08 | **Ausgangsbasis:** 4.2.0 / Schema v27 | **Ziel:** 4.3.0 | **Status:** Spezifikation freigegeben, Umsetzung offen
> **Entscheidung:** [DECISIONS.md](DECISIONS.md) D43-06 · **Verwendet von:** [SPEC-CLI.md](SPEC-CLI.md), [SPEC-ALERTING.md](SPEC-ALERTING.md)

## English (summary)

Cron, admin buttons and CLI commands call the same service methods today but each wraps them differently (cron:
lock files and HTTP codes; admin: flash messages; CLI: new). 4.3 adds three small shared pieces: an
`OperationResult` value object with a fixed status set and mappings to HTTP status and exit code, an `OperationLock`
that generalises the two existing cron lock files, and a `Preflight` that checks update lock, database, schema,
writable directories and platform once per operation. No behaviour of 4.2.0 changes for existing callers.

## Deutsch

### 1. Ist-Stand 4.2.0

| Pfad | Sperre | Ergebnis | Zeitbudget |
|---|---|---|---|
| `cron.php` (CLI/Web) | `cache/.cron-run.lock`, `cache/.cron-mail.lock` (`CronRunnerService::acquireLock()`, `flock` nicht blockierend) | Array `success`, `task`, `mode`, `source`, `result`, `error_code` (`invalid_task`, `lock_active`, `lock_unavailable`) → HTTP 200/400/429/500 bzw. Exit 0/1 | Web 300 s (`CronRunnerService::WEB_TIME_LIMIT_SECONDS`), `remainingSeconds()` |
| Update-Sperre | `cache/.update.lock` (Inhalt: Ablaufzeit, Höchstalter 60 min) | Web 503 + `Retry-After`, CLI Exit 75 | – |
| Admin-Knöpfe (Backup, Cache, Retention, Queue, Suche) | keine gemeinsame Sperre; Backup und Retention ohne Sperre gegen gleichzeitigen Cron | Dienst-Arrays bzw. `WP_Error`, Flash-Meldung | PHP-Standard des Webservers |
| Batch-Dienste | `DataRetentionService::deleteInBatches()` mit `PRUNE_TIME_BUDGET_SECONDS`, `WebhookService::deliverDue($limit, $timeBudget)`, `MailQueueService::processDueJobs()` | eigene Arrays | je Dienst |

Folge: Ein Backup aus dem Admin und ein gleichzeitiges tägliches Cron-Backup laufen parallel; Fehlerbilder heißen je
Weg anders; die CLI müsste jede Abbildung ein drittes Mal schreiben.

### 2. Ergebnisobjekt

```php
namespace CMS\Services\Ops;

final class OperationResult
{
    public const OK = 'ok', WARNING = 'warning', ERROR = 'error', SKIPPED = 'skipped', LOCKED = 'locked', UNAVAILABLE = 'unavailable', INVALID = 'invalid';

    public function __construct(
        public readonly string $status,
        public readonly string $operation,      // z. B. "backup.create"
        public readonly string $message = '',   // redigiert, für Menschen
        public readonly array  $data = [],      // redigiert, maschinenlesbar
        public readonly ?string $errorCode = null,
        public readonly int    $durationMs = 0,
    ) {}

    public function exitCode(): int;   // ok 0, warning 3, error 1, skipped 0, locked 75, unavailable 69, invalid 2
    public function httpStatus(): int; // ok 200, warning 200, error 500, skipped 200, locked 429, unavailable 503, invalid 400
    public static function fromLegacy(array $serviceResult, string $operation): self; // success/error_code → Status
}
```

`fromLegacy()` bildet die vorhandenen Rückgaben ab (`success`, `error_code`, `WP_Error`), damit Dienste in 4.3 nicht
umgeschrieben werden müssen. Die HTTP-Codes für `cron.php` bleiben exakt wie in 4.2.0.

### 3. Sperren

`CMS\Services\Ops\OperationLock::acquire(string $name): ?OperationLock` (nicht blockierend) und `release()`;
Dateien unter `cache/`, Name `.<name>.lock`, `flock(LOCK_EX | LOCK_NB)`, Freigabe auch über `__destruct`.

| Name | Datei | Nutzer |
|---|---|---|
| `cron-run` | `cache/.cron-run.lock` (unverändert) | Cron-Hooks stündlich/täglich, `cron:run` |
| `cron-mail` | `cache/.cron-mail.lock` (unverändert) | Mail-Queue aus Cron, `queue:work`, Admin „Warteschlange verarbeiten“ |
| `backup` | `cache/.backup.lock` | Admin-Backup, Cron-Backup, `backup:create`, Offsite-Wiederholung |
| `schema-update` | `cache/.schema-update.lock` | Admin-Datenbank-Update, `schema:update`, Update-Ablauf |
| `search-reindex` | `cache/.search-reindex.lock` | Admin „Index neu aufbauen“, `search:reindex` |
| `retention` | `cache/.retention.lock` | täglicher Cron-Schritt, Admin „Jetzt ausführen“, `retention:run` |

Nicht anlegbare Sperrdatei → `UNAVAILABLE` (wie heute `lock_unavailable`), belegte Sperre → `LOCKED`. Der bestehende
Sonderfall „Mail-Queue läuft trotz aktivem `cron-run`“ bleibt erhalten.

### 4. Preflight

`CMS\Services\Ops\Preflight::run(array $requires): OperationResult` mit den Bausteinen

| Baustein | Prüfung | Fehlstatus |
|---|---|---|
| `update_lock` | `cache/.update.lock` gültig (gleiche Regel wie `cron.php`) | `LOCKED` |
| `database` | Verbindung und `SELECT 1` | `UNAVAILABLE` |
| `schema_current` | `DatabaseUpdateRunner::getStatus()` ohne ausstehendes Update (nur für Schreiboperationen auf Inhalte) | `ERROR` mit Hinweis auf `schema:update` |
| `writable:<dir>` | `cache/`, `backups/`, `uploads/`, `logs/` beschreibbar | `UNAVAILABLE` |
| `platform` | PHP ≥ 8.4.1 und Pflicht-Erweiterungen aus `EnvironmentInfoService::extensions()` | `UNAVAILABLE` |
| `maintenance` | Wartungsmodus aktiv → nur Operationen mit `allowed_in_maintenance` | `SKIPPED` |

Jede Operation deklariert ihre Bausteine; Admin, Cron und CLI rufen denselben Preflight vor demselben Dienst.

### 5. Zeitbudget und Wiederaufnahme

- **Web:** wie bisher 300 s (`WEB_TIME_LIMIT_SECONDS`); Batches prüfen `CronRunnerService::remainingSeconds()`.
- **CLI:** ohne PHP-Zeitlimit, aber `--time-limit=<s>` setzt ein Budget, das an dieselben Batch-Parameter
  (`$timeBudgetSeconds`) weitergereicht wird.
- **Wiederaufnahme:** Batch-Operationen sind idempotent und melden `data.remaining > 0` mit Status `WARNING`; ein
  erneuter Aufruf setzt fort. Keine persistente Fortschrittstabelle in 4.3.
- **Hängende Arbeit:** `MailQueueService::releaseStaleProcessingJobs()` (900 s) bleibt die einzige Rückholung
  verwaister Zustände; Sperrdateien brauchen keine, weil `flock` mit dem Prozess endet.

### 6. Fehlerbild und Alerts

Jede Operation mit Status `ERROR` oder `UNAVAILABLE` aus Cron oder CLI ruft die zugeordnete Alert-Quelle
([SPEC-ALERTING §3](SPEC-ALERTING.md#3-quellen-430-v43-04)); Admin-Aufrufe zeigen den Fehler direkt und lösen keinen
Alert aus (der Mensch sieht ihn bereits). `LOCKED` und `SKIPPED` sind nie alarmwürdig.

### 7. Kompatibilität

- `cron.php`: gleiche Parameter, Ausgaben, HTTP- und Exitcodes wie 4.2.0 (Regressionstest in `TESTS/worker`).
- Rückgaben der Dienste bleiben Arrays; `OperationResult` ist eine Hülle in den Aufrufern.
- Neue Sperren (`backup`, `retention`, `search-reindex`, `schema-update`) können erstmals „läuft bereits“ melden, wo
  4.2.0 doppelt lief. Das ist die beabsichtigte Verhaltensänderung und steht im Changelog.
