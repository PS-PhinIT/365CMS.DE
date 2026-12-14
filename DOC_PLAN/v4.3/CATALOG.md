# 365CMS 4.3: Releasekatalog

> **Stand:** 2026-12-07 | **Baseline:** 4.2.0 | **Ziel:** 4.3.0 / Schema v28 | **Ausgeliefert:** 4.3.0 (14.12.2026)

4.3 ist der Betriebsrelease für zentrale Wartung und Alerting. Größere
Inhalts-, Editor- und API-Funktionen sind nach 4.4.0 verschoben.

## Verbindlicher Kern

| ID | Pri. | Status | Fähigkeit | Abnahme | Spezifikation | Pakete |
|---|---|---|---|---|---|---|
| V43-01 | MUST | [ ] spezifiziert | Zentrale CLI unter `CMS/cli.php` | sichere Unterbefehle, Web-SAPI-Sperre, Exitcodes 0/1/2/3/4/75, JSON-/Textmodus, Audit mit `source=cli` | [CLI.md](CLI.md) | W2.0–W2.5 |
| V43-02 | MUST | [ ] spezifiziert | Echtzeit-Alerting: Webhook-Ereignis `alert.raised`, Hook `cms_alert_raised` | Entprellung, Cooldown je Schwere, Mail-Budget, Rekursionsschutz, `alert_state` (v28), Tests | [ALERTING.md](ALERTING.md), [DATA-MODEL.md](DATA-MODEL.md) | W3.0–W3.2, W3.5, W3.6 |
| V43-03 | MUST | [ ] spezifiziert | Gemeinsames Preflight-/Worker-Modell | CLI, Cron und Admin verwenden dieselben Sperren (`cache/locks/`), Vorprüfungen, Zeitbudgets und `RunResult` | [WORKER-PREFLIGHT.md](WORKER-PREFLIGHT.md) | W1.1–W1.3, W1.5 |
| V43-04 | SHOULD | [ ] spezifiziert | Betriebsreife Alert-Quellen | Cron (Fehler, Ausfall, Callback), Sicherung (Fehler, Alter), Offsite, Update, Schema, Mail-Warteschlange, Sicherheits-Scan, Webhook, Speicher | [ALERTING.md, Quellen](ALERTING.md#quellen) | W3.3, W3.4 |
| V43-05 | SHOULD | [ ] spezifiziert | Redigierte Betriebsdiagnostik | Alert-/CLI-Kontext und Diagnosebericht enthalten keine Secrets, Tokens oder personenbezogenen Inhalte | [SECURITY-PRIVACY.md](SECURITY-PRIVACY.md), [ALERTING.md, Kontext](ALERTING.md#kontext) | W1.4 |

## Unterstützende Kandidaten

| ID | Pri. | Status | Fähigkeit | Grenze |
|---|---|---|---|---|
| V43-06 | SHOULD | PROPOSED | Maschinenlesbare Konfigurations-Snapshots | nur Betriebsstatus und nach Freigabe; Secrets bleiben ausgeschlossen. Teilweise durch `status --json` und `diagnose` abgedeckt; eigener Export erst nach Bedarf |
| V43-07 | SHOULD | PROPOSED | Einheitlicher Diagnose-/Health-Export | keine zweite Monitoring-Plattform. Vorschlag: `status --json --exit-on=` als Monitoring-Schnittstelle, `/health` bleibt minimal |
| V43-08 | COULD | PROPOSED | Cache-/Query-Budget im CLI-Report | kein neuer Cache-Vertrag; nur beobachtbar machen |
| V43-09 | COULD | [ ] | Community-P2-Nachlauf | nur kleine, sauber abgegrenzte Moderations-/Benachrichtigungsteile; keine 4.4-Content-Migration voraussetzen |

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
- neue Commerce-, Mitglieder- oder Community-Domänen.

## Abnahme

Testfälle und Freigabekriterien: [TEST-PLAN.md](TEST-PLAN.md). Gesamtlauf aller Suiten einschließlich der neuen
Suiten `cli`, `ops` und `alerting` auf PHP 8.4 und 8.5, MariaDB-Lauf in der CI.

Zusätzlich:

- jede Schreiboperation über CLI wird auditiert;
- Web-Aufruf von `cli.php` wird abgelehnt;
- Cron/Admin/CLI teilen Sperr-, Retry- und Zeitbudgetregeln;
- Alerting ist dedupliziert und enthält keine Secrets;
- der 4.3-Release enthält keine vorbereitende, aber unvollständige 4.4-Schemaänderung;
- die Gate-Punkte aus [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md) sind geschlossen oder vom Betreiber angenommen.
