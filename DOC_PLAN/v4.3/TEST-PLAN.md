# 365CMS 4.3: Testplan

> **Stand:** 2026-12-08 | **Ziel:** 4.3.0 | **Rahmen:** `TESTS/<suite>/run.php`, `TESTS/lib/TestRunner.php`, Mutanten nach Muster `TESTS/community-mutants/`

Alle neuen Suiten laufen ohne Datenbank und ohne Netz (SQLite-Attrappe bzw. Ersatzdienste wie in
`TESTS/admin-menu` und `TESTS/webhooks`) und werden von `php TESTS/run-all.php` automatisch gefunden. Neue Suiten
in `.gitignore` freischalten (`!/TESTS/<suite>/`, `!/TESTS/<suite>/run.php`) und in `DOC/FILELIST.md` und
`DOC/FILESTRUCTUR.md` aufnehmen.

## 1. `TESTS/worker` (V43-03)

| Fall | Erwartung |
|---|---|
| `OperationResult::exitCode()`/`httpStatus()` für alle sieben Status | Tabelle aus [SPEC-WORKER §2](SPEC-WORKER.md#2-ergebnisobjekt) |
| `fromLegacy()` mit `lock_active`, `lock_unavailable`, `invalid_task`, `success=false`, `WP_Error` | `LOCKED`, `UNAVAILABLE`, `INVALID`, `ERROR`, `ERROR` |
| `OperationLock` zweimal gleicher Name im selben Prozess bzw. Kindprozess | zweiter Versuch `null` |
| Sperrverzeichnis nicht beschreibbar | `UNAVAILABLE` |
| Preflight mit gültiger/abgelaufener/leerer `.update.lock` | `LOCKED` / ok / `LOCKED` für 60 min ab Änderungszeit |
| `cron.php`-Regression | gleiche HTTP-Codes (200/400/429/500) und Exitcodes (0/1/75) wie 4.2.0 |

## 2. `TESTS/cli` (V43-01)

| Fall | Erwartung |
|---|---|
| Aufruf mit simulierter Web-SAPI | 404, keine Ausgabe, kein `require` von `config.php` davor (Quelltextprüfung + Prozesslauf mit `php-cgi`, falls vorhanden) |
| Parser: `--a=b`, `--flag`, `--`, unbekannte Option, fehlender Pflichtwert, doppelte Option | Werte bzw. Exit 2 |
| `list`, `help`, unbekannter Befehl | Exit 0 / 0 / 2 |
| `--json` | genau ein gültiges JSON-Objekt auf STDOUT mit allen Pflichtfeldern; Diagnose nur STDERR |
| Exitcodes 0/1/2/3/69/75/77 | je mindestens ein Befehl mit Ersatzdienst |
| Ausführung als EUID 0 ohne/mit `--allow-root` | 77 / läuft |
| destruktiver Befehl ohne Terminal ohne `--yes` | 2, Dienst nicht aufgerufen |
| `--password-stdin` | Passwort aus STDIN, nie in Audit, Ausgabe oder Ausnahmetext; Passwort als Argument → 2 |
| Audit | jeder Schreibbefehl genau ein Eintrag mit `source=cli`, `os_user`, redigierten Argumenten |
| Plugin-Befehl `cache:clear` über `cms_cli_commands` | verworfen, protokolliert; `myplugin:sync` registriert |
| `system:health --json` | Schema stabil (Abschnitte, Ampel), Exit 0/3/1 je Zustand |
| `cron:run` belegt | Exit 75, `status=locked` |

## 3. `TESTS/alerting` (V43-02, V43-04, V43-05)

| Fall | Erwartung |
|---|---|
| Schlüsselprüfung | gültige/ungültige Schlüssel inkl. Länge 120/121, Großbuchstaben, Leerzeichen |
| erster `raise()` | Zustellung an alle Kanäle ≥ Schwelle, `raised_count=1` |
| Wiederholung im Cooldown | `suppressed`, `suppressed_count` steigt, keine Zustellung |
| Wiederholung nach Cooldown | Zustellung mit „trat n× auf“, `suppressed_count=0` |
| Schwere steigt im Cooldown | sofortige Zustellung |
| globale Bremse (31. Mail in einer Stunde) | Sammelmail statt Einzelmail |
| Mail-Warteschlange aus/hängend bei `critical` | Direktversand über `MailService`-Ersatz |
| Kanalfehler | Log-Eintrag, kein weiterer Alert (Wiedereintritt) |
| `resolve()` | `resolved_at` gesetzt, Webhook `alert.resolved`, Admin-Hinweis weg; erneuter `raise()` öffnet wieder |
| `acknowledge()` | Admin-Hinweis weg, Zustand offen |
| Redaktion | Korpus mit Passwort-, Token-, JWT-, `Bearer`-, AKIA-, PEM-, URL-mit-Zugangsdaten-, E-Mail-, IPv4/IPv6-, Pfad-, Steuerzeichen- und Überlängen-Werten; keiner erscheint im Klartext in DB-Zeile, Mail, Webhook, Admin, CLI |
| Zeitspalten | UTC aus PHP, Test mit `date_default_timezone_set('Europe/Berlin')` am Sommerzeitwechsel |
| Quellen | je Quelle aus [SPEC-ALERTING §3](SPEC-ALERTING.md#3-quellen-430-v43-04) ein Auslöser und eine Entwarnung mit Ersatzdienst |
| `SecurityAlertService` | sendet keine eigene Mail mehr, sondern genau einen `raise()` je Typ |
| Webhook-Ereignisse | `alert.raised`, `alert.resolved` in `WebhookService::events()` und in der Oberfläche wählbar |

Mutanten (mindestens): Cooldown-Vergleich `>` statt `>=`, Redaktor ohne Schlüssel-Regel, Bremse ausgeschaltet,
Schwere-Erhöhung umgeht Cooldown nicht, Wiedereintrittsschutz entfernt.

## 4. `TESTS/schema-v28`

Neuinstallation = Upgrade v27 → v28: Tabelle `alert_state` mit Spalten, Indizes, Kollation; `REQUIRED_*`-Vertrag;
Capability `alerts.manage` nur für `admin`; Upgrade idempotent; keine weitere Schemaänderung gegenüber v27 (D43-07).
`TESTS/schema-upgrade` um den Pfad v27 → v28 erweitern.

## 5. Bestehende Suiten, die berührt werden

`security` (Header-/`.htaccess`-Regel für `cli.php`), `webhooks` (neue Ereignisse), `admin-menu` (neue Seite
*Alerting*, Capability), `release-package` (`cli.php` im Paket, Update-Paket enthält sie), `functions`
(Sprachschlüssel `alerting.*`, `cli.*` beidseitig).

## 6. Manuelle Betriebsabnahme (W4)

| Lauf | Umgebung | Nachweis |
|---|---|---|
| `system:health --json` in Monitoring | Linux, PHP 8.4, MariaDB | Exitcode und Ausgabe bei grün, gelb (Backup alt), rot (DB aus) |
| Cron und Admin-Backup gleichzeitig | Testinstallation | zweiter Aufruf meldet „läuft bereits“ |
| Alert-Sturm | 100 `raise()` in 1 min über 5 Schlüssel | ≤ 30 Mails/h, Sammelmail, Webhook-Wiederholungen begrenzt |
| Mail-Warteschlange gestoppt | Cron ohne Mailschritt | `mail.queue_stuck` per Direktversand, kein Schleifenalarm |
| Update während CLI-Lauf | `.update.lock` anlegen | neuer CLI-Aufruf Exit 75 |
