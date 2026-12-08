# 365CMS 4.3: Lieferplan

> **Stand:** 2026-12-08 | **Kernziel:** CLI + Alerting | **Schema:** v27 → v28

## W0 – Entscheidungen ✅ abgeschlossen (08.12.2026)

- [x] [CLI-Spezifikation](../v4.1/06-CLI-ALERTING.md) gegen 4.2.0-Code verifiziert; Abweichungen in
  [SPEC-CLI §1](SPEC-CLI.md#1-abgleich-mit-dem-420-code) und [SPEC-ALERTING §1](SPEC-ALERTING.md#1-abgleich-mit-dem-420-code).
- [x] Unterbefehle, Rechte, Exitcodes, Audit und Secret-Eingabe festgelegt (D43-01 … D43-03).
- [x] Alertquellen, Schwere, Deduplizierung, Cooldown und Kanäle festgelegt (D43-04, D43-05).
- [x] Worker-Vertrag festgelegt (D43-06); 4.4-Grenze und Schema v28 festgelegt (D43-07).
- [x] Testplan: [TEST-PLAN.md](TEST-PLAN.md).

## W1 – Gemeinsamer Betriebsvertrag (V43-03)

- `CMS\Services\Ops\OperationResult`, `OperationLock`, `Preflight`;
- `CronRunnerService` nutzt `OperationLock` (gleiche Dateien), `cron.php` unverändert im Verhalten;
- Admin-Knöpfe für Backup, Retention, Suche, Queue, Datenbank-Update laufen über Preflight und Sperre;
- `TESTS/worker`.

**Gate:** `cron.php` liefert dieselben HTTP- und Exitcodes wie 4.2.0; paralleles Admin-/Cron-Backup meldet „läuft bereits“.

## W2 – CLI-Befehle (V43-01, V43-07, V43-08)

Priorität:

1. `cli.php`, `Application`, `Input`, `Output`, `list`, `help`, `version`, `system:health`, `schema:status`;
2. `cache:clear`, `cron:run`, `queue:*`, `search:reindex`;
3. `backup:create|list|verify`, `retention:run`, `schema:update`;
4. `user:create`, `user:reset-password` mit `--password-stdin` und Bestätigung;
5. `.htaccess`-/nginx-Sperre, `TESTS/cli`, Doku `DOC/admin/system/CLI.md`.

Kein Befehl darf ein Web-Login, Session-Cookie oder ungeschütztes Klartext-Passwort
voraussetzen.

**Gate:** jeder Schreibbefehl auditiert; JSON-Schema von `system:health` stabil; Web-SAPI liefert 404.

## W3 – Alerting (V43-02, V43-04, V43-05)

- Schema v28 (`alert_state`, Capability `alerts.manage`), `TESTS/schema-v28`, `schema-upgrade`;
- `AlertService`, `AlertRedactor`, Kanäle Mail/Webhook/Admin, Ereignisse `alert.raised`/`alert.resolved`;
- Quellen aus [SPEC-ALERTING §3](SPEC-ALERTING.md#3-quellen-430-v43-04), `SecurityAlertService` als Quelle;
- Admin-Seite *System → Alerting*, `alerts:*`-Befehle, Sprachschlüssel;
- `TESTS/alerting` mit Redaktions-Korpus und Mutanten.

**Gate:** Alert-Sturm bleibt unter der Bremse; kein Secret im Korpus erscheint in einem Kanal.

## W4 – Betriebsabnahme

- erfolgreiche, fehlerhafte, abgebrochene und blockierte Befehle;
- Datenbankausfall und fehlende Erweiterungen;
- Queue-Locks und lange Jobs;
- Alert-Spam, doppelte Kanäle und Kanalfehler;
- Releasepaket (`cli.php` im Voll- und Update-Paket), Doku und Changelog.

## Pull-Request-Schnitt

| PR | Inhalt | Version im Changelog |
|---|---|---|
| 1 | W1 Worker-Vertrag | 4.3.0 (in Entwicklung) |
| 2 | W2 Stufe 1–2 (Grundgerüst, Lesebefehle, Cache/Cron/Queue/Suche) | 4.3.0 |
| 3 | W2 Stufe 3–5 (Backup, Retention, Schema, Benutzer, Webserver-Sperre) | 4.3.0 |
| 4 | W3 Schema v28 und `AlertService` mit Kanälen | 4.3.0 |
| 5 | W3 Quellen, Admin-Seite, `alerts:*` | 4.3.0 |
| 6 | W4 Abnahme, Release-Schnitt (Version, `update.json`, `RELEASE/`, SHA-256) | 4.3.0 |

## Nach 4.4 verschoben

- Inhaltsmodell B: [v4.4/V44-01](../v4.4/CATALOG.md#v44-01--custom-fields-und-eigene-inhaltstypen);
- N Sprachen: [v4.4/V44-02](../v4.4/CATALOG.md#v44-02--normalisiertes-n-sprachen-modell);
- Live Preview: [v4.4/V44-03](../v4.4/CATALOG.md#v44-03--live-splitscreen-vorschau);
- Managed API: [v4.4/V44-04](../v4.4/CATALOG.md#v44-04--managed-public-api);
- Konfigurations-Snapshots (V43-06) zusammen mit Config-as-Code.

## Release-Gates

| Gate | Kriterium |
|---|---|
| Sicherheit | Web-SAPI gesperrt, Audit, keine Secrets, bestätigte destruktive Befehle |
| Zuverlässigkeit | Timeout, Lock, Retry und Teilfehler sind reproduzierbar |
| Kompatibilität | `cron.php`, Admin-Abläufe und Dienst-Rückgaben aus 4.2.0 bleiben gleich; einzige gewollte Änderung: neue Sperren melden „läuft bereits“ |
| Schema | v27 → v28 nur `alert_state` und `alerts.manage`; Neuinstallation = Upgrade |
| Tests | `php TESTS/run-all.php` und die Suiten `worker`, `cli`, `alerting`, `schema-v28` |
| Release | Version, Schema, Manifeste und Changelog konsistent |
