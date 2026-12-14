# 365CMS 4.3: Lieferplan

> **Stand:** 2026-12-07 | **Kernziel:** CLI + Alerting | **Arbeitspakete:** [IMPLEMENTATION-PLAN.md](IMPLEMENTATION-PLAN.md) | **Ausgeliefert:** 4.3.0 (14.12.2026)

## W0 – Entscheidungen

- [x] CLI-/Alerting-Spezifikation aus [../v4.1/06-CLI-ALERTING.md](../v4.1/06-CLI-ALERTING.md) gegen 4.2.0-Code
  verifiziert (07.12.2026); Abweichungen in [ARCHITECTURE.md, Ist-Stand](ARCHITECTURE.md#ist-stand-420), neue
  Fassung in [CLI.md](CLI.md) und [ALERTING.md](ALERTING.md).
- [ ] Vorschläge D43-01 bis D43-06, D43-08 bis D43-10 in [DECISIONS.md](DECISIONS.md) freigeben.
- [x] MariaDB-Lauf in der CI (42X-03) vor Beginn von W1 (erledigt 07.12.2026).
- 4.4-Verträge ausdrücklich als Folgearbeit kennzeichnen; keine Vorab-Migration ([D43-07](DECISIONS.md#d43-07--44-grenze)).

## W1 – Gemeinsamer Betriebsvertrag (W1.1–W1.5)

- benannte Sperren unter `cache/locks/`, nachgezogen für Admin-Warteschlange, Datenbank-Update, Sicherung,
  Löschfristen und Core-Update;
- gemeinsamer Preflight für Admin, Konsole und Cron (Update-Prüfungen aus `UpdatesModule` verschoben);
- `RunResult`, `OpsContext` und `Redactor`;
- Fehlerisolierung im Cron, Hook `cms_backup_failed`, Audit im Datenbank-Update.

**Gate:** Sicherungs-, Update-, Cache-, Warteschlangen- und Diagnosepfade sind über Konsole und Admin konsistent.

## W2 – Konsole (W2.0–W2.5)

1. Rahmen: `cli.php`, Parser, Hilfe, Exitcodes, JSON, Audit, root-Sperre, `--no-plugins`, Webserver-Regeln;
2. `status`, `check`, `diagnose`, Wartung, Cache, Cron, Warteschlange;
3. Schema, Update-Vorprüfung, Sicherung (erstellen, auflisten, prüfen, Offsite);
4. Suche, Sitemap, Webhooks, Löschfristen, Konten (mit expliziter Bestätigung, Passwörter nur über STDIN);
5. `backup:restore` nur nach [D43-08](DECISIONS.md#d43-08--update-und-wiederherstellung-über-die-konsole);
6. Plugin-Befehle über `cms_cli_commands`.

Kein Befehl setzt ein Web-Login, Session-Cookie oder Klartext-Passwort als Argument voraus.

## W3 – Alerting (W3.0–W3.7)

- Schema v28 mit `alert_state` und Recht `manage_alerts`;
- `AlertService` mit Entprellung, Cooldown je Schwere, Mail-Budget, Entwarnung und Rekursionsschutz;
- Kanäle Mail, Webhook `alert.raised`, Admin-Hinweis; Hook `cms_alert_raised`;
- Quellen für Cron, Sicherung, Offsite, Update, Schema, Mail-Warteschlange, Sicherheits-Scan, Webhook und Speicher;
- Admin-Seite *Monitoring → Alarme* und Konsolenbefehle `alerts:*`;
- Testfälle für Secret- und Personenbezugs-Lecks.

## W5 – Betriebsabnahme

- erfolgreiche, fehlerhafte, abgebrochene und blockierte Befehle;
- Datenbankausfall und fehlende Erweiterungen;
- Warteschlangen-Sperren und lange Jobs;
- Alarmflut, doppelte Kanäle und Kanalfehler;
- Gate-Punkte aus [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md);
- Releasepaket, Doku und Changelog.

## Nach 4.4 verschoben

- Inhaltsmodell B: [v4.4/V44-01](../v4.4/CATALOG.md#v44-01--custom-fields-und-eigene-inhaltstypen);
- N Sprachen: [v4.4/V44-02](../v4.4/CATALOG.md#v44-02--normalisiertes-n-sprachen-modell);
- Live Preview: [v4.4/V44-03](../v4.4/CATALOG.md#v44-03--live-splitscreen-vorschau);
- Managed API: [v4.4/V44-04](../v4.4/CATALOG.md#v44-04--managed-public-api).

## Release-Gates

| Gate | Kriterium |
|---|---|
| Sicherheit | Web-SAPI gesperrt, Audit, keine Secrets, bestätigte destruktive Befehle |
| Zuverlässigkeit | Timeout, Lock, Retry und Teilfehler sind reproduzierbar |
| Kompatibilität | bestehende Aufrufe von `cron.php` und `update.php` (Crontab, Web-Cron, Admin) verhalten sich wie in 4.2.0 |
| Tests | Gesamtlauf mit den neuen Suiten `cli`, `ops`, `alerting`; MariaDB in der CI ([TEST-PLAN.md](TEST-PLAN.md#freigabe)) |
| Übernahme | Gate-Punkte aus [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md) geschlossen oder angenommen |
| Release | Version, Schema, Manifeste und Changelog konsistent |
