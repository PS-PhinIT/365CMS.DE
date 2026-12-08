# 365CMS 4.3: Releasekatalog

> **Stand:** 2026-12-08 | **Baseline:** 4.2.0 (plus 4.2.x-Audit-Patches) | **Ziel:** 4.3.0 / Schema v28

4.3 ist der Betriebsrelease für zentrale Wartung und Alerting. Größere
Inhalts-, Editor- und API-Funktionen sind nach 4.4.0 verschoben.

Statusspalten: **Spez.** = Spezifikation (✅ freigegeben), **Code** = Umsetzung (`[ ]` offen, `[~]` in Arbeit, `[x]` fertig).

## Verbindlicher Kern

| ID | Pri. | Spez. | Code | Fähigkeit | Spezifikation | Abnahme |
|---|---|---|---|---|---|---|
| V43-01 | MUST | ✅ | [ ] | Zentrale CLI unter `CMS/cli.php` | [SPEC-CLI.md](SPEC-CLI.md) | sichere Unterbefehle, Web-SAPI-Sperre, Exitcodes, JSON-/Textmodus, Audit |
| V43-02 | MUST | ✅ | [ ] | Echtzeit-Alerting über `alert.raised` | [SPEC-ALERTING.md](SPEC-ALERTING.md) §2, §4, §5 | Deduplizierung, Cooldown, sichere Kanäle, `alert_state`, Tests |
| V43-03 | MUST | ✅ | [ ] | Gemeinsames Preflight-/Worker-Modell | [SPEC-WORKER.md](SPEC-WORKER.md) | CLI, Cron und Admin verwenden dieselben Sperren, Limits, Exit-/Statuswerte |
| V43-04 | SHOULD | ✅ | [ ] | Betriebsreife Alert-Quellen | [SPEC-ALERTING.md](SPEC-ALERTING.md) §3 | Cron, Backup, Update, Mail-Queue, Firewall/Sicherheit, Offsite-Upload, Webhook, Speicher, Schema |
| V43-05 | SHOULD | ✅ | [ ] | Redigierte Betriebsdiagnostik | [SPEC-ALERTING.md](SPEC-ALERTING.md) §6, [SPEC-CLI.md](SPEC-CLI.md) §5 | Alert-/CLI-Kontext enthält keine Secrets, Tokens oder personenbezogenen Inhalte |

## Unterstützende Kandidaten (entschieden)

| ID | Pri. | Entscheidung | Umsetzung |
|---|---|---|---|
| V43-06 | – | **OUT für 4.3** (D43-07): Maschinenlesbare Konfigurations-Snapshots werden mit Config-as-Code in 4.4 neu bewertet | – |
| V43-07 | SHOULD | **angenommen** als `php CMS/cli.php system:health --json` (Ampel je Abschnitt, Exitcode für Monitoring); keine zweite Monitoring-Plattform | Teil von V43-01 |
| V43-08 | COULD | **angenommen, eingeschränkt**: `system:health --section=performance` liest vorhandene Werte (`PerformanceSafetyNetService`, `CoreWebVitalsService`, Cache-Status); kein neuer Cache-Vertrag | Teil von V43-01, darf entfallen |
| V43-09 | COULD | bleibt optional: nur kleine, abgegrenzte Community-P2-Teile nach Priorisierung in [STATUS.md](../STATUS.md); keine 4.4-Content-Migration voraussetzen | separat |

## Vorbedingungen aus der 4.2.x-Linie

4.3.0 baut auf dem Stand nach dem Audit 4.2.0 (AP-01 … AP-20, Versionen 4.2.1 … 4.2.20) auf. Offene 4.2.x-Punkte
(42X-01 … 42X-06, siehe [../v4.2.X/CATALOG.md](../v4.2.X/CATALOG.md)) blockieren 4.3.0 nicht, werden aber nicht in
4.3 umetikettiert. Ausnahme: Befunde aus AP-09 und AP-18, die `cron.php`, Sperren oder Betriebsdiagnose betreffen,
werden vor W1 eingearbeitet, weil der Worker-Vertrag darauf aufsetzt.

## Nach 4.4 verschoben

| 4.4-Katalog | Inhalt |
|---|---|
| V44-01 | Custom Fields und eigene Inhaltstypen |
| V44-02 | normalisiertes N-Sprachen-Modell |
| V44-03 | Live-Splitscreen-Vorschau |
| V44-04 | Managed API, Client Credentials/API-Keys und OpenAPI |

Damit gelten die Custom-Field-, Sprach-, Preview- und Managed-API-Punkte aus der
ersten Marktsichtung nicht als 4.3-Umfang. Maßgeblich sind
[`../v4.4/CATALOG.md`](../v4.4/CATALOG.md) und
[`../v4.4/ROADMAP.md`](../v4.4/ROADMAP.md).

## 4.3-Nichtziele

- neue Datenmodelle für Custom Fields oder eigene Inhaltstypen;
- Migration der festen DE/EN-Spalten;
- Live-Preview im Editor;
- neue Integrationsschlüssel, Client Credentials oder OpenAPI;
- GraphQL;
- neue Commerce-, Mitglieder- oder Community-Domänen;
- Restore, Core-/Plugin-Installation und Einstellungs-Schreiben über die CLI;
- eigene Kanäle für Slack/Teams/PagerDuty (nur über Webhook).

## Abnahme

```bash
php TESTS/run-all.php
php TESTS/worker/run.php
php TESTS/cli/run.php
php TESTS/alerting/run.php
php TESTS/schema-v28/run.php
```

Zusätzlich (Details in [TEST-PLAN.md](TEST-PLAN.md)):

- jede Schreiboperation über CLI wird auditiert;
- Web-Aufruf von `cli.php` wird abgelehnt (PHP und Webserver-Regel);
- Cron/Admin/CLI teilen Sperr-, Retry- und Zeitbudgetregeln;
- Alerting ist dedupliziert, gebremst und enthält keine Secrets;
- der 4.3-Release enthält keine vorbereitende, aber unvollständige 4.4-Schemaänderung.
