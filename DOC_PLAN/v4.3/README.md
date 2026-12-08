# 365CMS 4.3: Releasekatalog

> **Stand:** 2026-12-08 | **Ausgangsbasis:** 4.2.0 / Schema v27 (plus Audit-Patches 4.2.1 … 4.2.20) | **Zielversion:** 4.3.0 / Schema v28
> **Planungsstatus:** W0 abgeschlossen – Spezifikationen, Entscheidungen und Testplan freigegeben; Umsetzung offen.

Dieses Verzeichnis bündelt Umfang, Spezifikation und Abnahme für 4.3.0. Die Kandidaten aus der ersten Marktsichtung
sind entschieden (angenommen, eingeschränkt oder nach 4.4 verschoben); siehe [CATALOG.md](CATALOG.md).

## Verbindlicher Kern

1. zentrale CLI `CMS/cli.php` ([SPEC-CLI.md](SPEC-CLI.md));
2. Echtzeit-Alerting mit sicheren Kanälen, `alert.raised`/`alert.resolved` und Tabelle `alert_state` ([SPEC-ALERTING.md](SPEC-ALERTING.md));
3. gemeinsamer Preflight-/Worker-Vertrag für CLI, Cron und Admin ([SPEC-WORKER.md](SPEC-WORKER.md));
4. optionale, unabhängige Community-P2-Nacharbeiten.

Custom Fields, beliebig viele Sprachen, Live Preview und Managed API sind verbindlich
nach [Release 4.4](../v4.4/README.md) verschoben.

## Prioritäten

- `MUST` – Kernlieferung oder zwingende Vorbedingung
- `SHOULD` – hoher Nutzwert, nach Kernarchitektur wahrscheinlich sinnvoll
- `COULD` – sinnvoller Ausbau, aber ohne Blockade des Releases
- `OUT` – bewusst außerhalb 4.3

## Dokumente

| Dokument | Zweck |
|---|---|
| [CATALOG.md](CATALOG.md) | priorisierter 4.3-Katalog mit Spezifikations- und Umsetzungsstatus |
| [SPEC-CLI.md](SPEC-CLI.md) | CLI: Aufruf, Exitcodes, JSON, Befehle, Sicherheit, Klassen |
| [SPEC-ALERTING.md](SPEC-ALERTING.md) | Alerting: Ereignis, Quellen, `alert_state` (v28), Kanäle, Redaktion, Einstellungen |
| [SPEC-WORKER.md](SPEC-WORKER.md) | gemeinsames Ergebnisobjekt, Sperren, Preflight, Zeitbudget |
| [DECISIONS.md](DECISIONS.md) | festgelegte Entscheidungen D43-01 … D43-07 |
| [ROADMAP.md](ROADMAP.md) | Lieferwellen W0–W4, PR-Schnitt und Gates |
| [TEST-PLAN.md](TEST-PLAN.md) | Suiten `worker`, `cli`, `alerting`, `schema-v28`, manuelle Abnahme |
| [CMS-COMPARISON.md](CMS-COMPARISON.md) | belastbarer Vergleich mit offiziellen CMS-Quellen |
| [SOURCES.md](SOURCES.md) | lokale Evidenz und externe Quellen |

Die historische Spezifikation [v4.1/06-CLI-ALERTING.md](../v4.1/06-CLI-ALERTING.md) bleibt als Baseline erhalten;
bei Abweichungen gelten die Dokumente in diesem Ordner.

## Nicht duplizieren

Bereits ausgeliefert und deshalb nicht als 4.3-Neuentwicklung zu führen:

- Entwurf/`pending`/Freigabe-Verlauf, Revisionen, Vorschau-Links;
- Rollen, granulare Capabilities, MFA, Passkeys, SSO, Audit-Log;
- REST-/JSON-Endpunkte, optionale Bearer-Anmeldung, Webhooks;
- Formulare, Newsletter, Mitglieder/Abos, Medienbibliothek und Bildableitungen;
- MultiSite-Grundlage, feste DE/EN-Lokalisierung, Sitemaps, Suche und Feed-Pfade;
- Community P1 und Schema v27;
- Sicherheits-Sammelmail (`SecurityAlertService`), Admin-Hinweise (`AdminNoticeService`) und Cron-Sperren – 4.3 baut
  darauf auf, statt sie zu ersetzen.

Erweiterungen dieser Bereiche werden für 4.4 geplant. 4.3 enthält dafür keine
vorbereitende Schema- oder Routenänderung, sofern sie nicht für CLI/Alerting nötig ist.

## Schnittstelle zur 4.2.x-Linie

Reproduzierbare 4.2.0-Fehler und P1-Abnahmefehler bleiben in
[`../v4.2.X/`](../v4.2.X/README.md). Sie werden nicht als 4.3-Feature umetikettiert.
