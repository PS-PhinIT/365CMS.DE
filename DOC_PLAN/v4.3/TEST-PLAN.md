# 365CMS 4.3: Testplan

> **Stand:** 2026-12-07 | **Status:** Plan | **Ausgeliefert:** 4.3.0 (14.12.2026)

## Testebenen

| Ebene | Werkzeug | Umgebung |
|---|---|---|
| Einheit und Vertrag | eigene Test-Runner (wie alle Suiten), SQLite im Speicher wo möglich | PHP 8.4 und 8.5 in der CI |
| Integration | Suiten mit `CMS_TEST_DB_*` gegen echte Datenbank | MariaDB 10.11 (CI, 42X-03), MySQL 8.0 (CI-Beobachtungsjob, Fehlschlag blockiert nicht) |
| Konsole Ende-zu-Ende | Prozessaufruf `php CMS/cli.php …` mit Prüfung von Exitcode, STDOUT, STDERR | Testinstallation mit MariaDB |
| Web | PHP-Entwicklungsserver + Playwright, axe-core für die Alarmseite | Chromium |

Neue Suiten: `cli` (Parser, Befehle, Ausgabe), `ops` (Sperren, Preflight, RunResult), `alerting` (Dienst, Kanäle,
Quellen, Redaktion). Alle drei laufen im Gesamtlauf mit.

## Konsole (`cli`)

| Fall | Erwartung |
|---|---|
| Aufruf über Web-SAPI (simuliert und über PHP-Server) | 404, leerer Körper, kein Laden von `config.php` |
| `help`, `--version`, unbekannter Befehl, unbekannte Option, `--password=x` | Exit 0 / 0 / 2 / 2 / 2 |
| Lauf als root (simuliert) ohne/mit `--allow-root` | Exit 4 / normal |
| Update-Sperre gültig | `status` Exit 0, `cache:clear` Exit 75 |
| `--json` bei jedem Befehl | genau ein gültiges JSON-Objekt, Pflichtfelder vorhanden, nichts sonst auf STDOUT |
| `--quiet` | STDOUT leer bei Erfolg |
| Z-Befehl ohne Terminal und ohne `--yes` | Exit 2, keine Wirkung |
| `user:create --password-stdin` mit schwachem Passwort | Exit 1, Richtlinienfehler, kein Konto |
| `user:create` ohne STDIN | Exit 2 |
| jeder S-Befehl | genau ein Audit-Eintrag mit `source=cli`, `os_user`, `exit_code` |
| Plugin registriert Core-Namen, ungültigen Namen, gültigen Namen | verworfen / verworfen / ausführbar |
| `--no-plugins` mit werfendem Plugin | `status` Exit 0 |
| `cache:opcache-reset` | Marke angelegt; erster Web-Request entfernt sie |
| `cron.php --task=hourly` (Bestand) | Verhalten wie 4.2.0 (Ausgabe, Exitcodes) |
| `update.php --status` (Bestand) | gleiches JSON wie 4.2.0 |

## Sperren und Vorprüfung (`ops`)

| Fall | Erwartung |
|---|---|
| zweiter Erwerb derselben Sperre im Nachbarprozess | `null`, Konsole Exit 75 |
| Prozessabbruch (SIGKILL) während gehaltener Sperre | nächster Erwerb gelingt |
| alte Sperrdatei `cache/.cron-run.lock` von 4.2-Prozess gehalten | `cron` gilt als belegt |
| Admin „Jetzt verarbeiten“ während `queue:run` | Meldung „läuft bereits“, keine doppelte Mail |
| Preflight mit simuliertem freiem Speicher 0,9 / 1,5 / 3 GB | blockiert / Warnung / ok |
| fehlende Pflicht-Erweiterung | blockiert, Code `extension_missing` |
| Admin-Update-Vorprüfung und `update:preflight` | identisches Ergebnis |
| `RunResult::fromLegacy()` für Cron, Datenbank-Update, Sicherung | Status und Code korrekt übersetzt |
| Cron: ein Callback in `cms_cron_daily` wirft | übrige Callbacks laufen, Alarm `cron.callback_failed:cms_cron_daily` |

## Alarme (`alerting`)

| Fall | Erwartung |
|---|---|
| erster `raise()` | Zustellung an alle Kanäle über Schwelle, `alert_state`-Zeile |
| Wiederholung im Cooldown | keine Zustellung, `suppressed_count` steigt |
| Cooldown abgelaufen | eine Zustellung mit „n× seit letzter Meldung“, Zähler 0 |
| Schwere steigt im Cooldown (`warning` → `error`) | sofortige Zustellung |
| `resolve()` nach Zustellung | Entwarnung (wenn `alerts.send_resolved`), neue Phase beim nächsten `raise()` |
| 1 000 Aufrufe in einer Minute, 50 Schlüssel | höchstens 15 Mails für Nicht-critical (Budget 20 minus Reserve 5, seit 4.3.2), alle Admin-Hinweise vorhanden |
| zwei Prozesse melden gleichzeitig | genau eine Zustellung |
| Mail-Kanal wirft | Webhook und Admin-Hinweis trotzdem; Alarm `mail.*` nicht über die Warteschlange |
| Webhook-Quelle | kein `alert.raised` für Quelle `webhook` |
| Hook `cms_alert_raised` ruft `raise()` | verschachtelter Aufruf verworfen |
| Kontext mit Passwort, Token, JWT, Adresse, IP, `https://u:p@host` | alles ersetzt, auch in Mailtext und Webhook-Nutzlast |
| Ausnahme mit sensibler Meldung | nur Klasse und Code im Alarm |
| ungültiger Schlüssel, zu langer Titel | `Rejected`, keine Ausnahme beim Aufrufer |
| Upgrade mit gesetztem `security_alerts.last_sent` | keine sofortige Sicherheitsmail nach dem Update |
| Quellen: Cron-Fehler, Cron-Ausfall, Sicherung fehlgeschlagen/zu alt, Offsite, kritisches Update, Schema ausstehend/fehlgeschlagen, Warteschlange alt/vergiftet, Sicherheits-Scan, Webhook abgeschaltet, Speicher | je Quelle ein Fall mit Auslösung und Entwarnung |
| Admin: Übersicht, Bestätigen (POST + CSRF), Einstellungen ohne `manage_alerts` | Liste, bestätigt, 403 |
| Aufbewahrung | entwarnte Zeile nach 90 Tagen gelöscht, offene bleibt |

## Schema v28

- Neuinstallation: 119 Tabellendefinitionen, `alert_state` vollständig, `manage_alerts` für `admin`.
- Upgrade v26 → v28 und v27 → v28 auf MariaDB 10.11 und MySQL 8.0; zweiter Lauf ohne Änderung.
- `DatabaseUpdateRunner::missingSchemaElements()` erkennt fehlende Tabelle, Spalte und Index.
- Schema-Snapshot und Summenvertrag angepasst (119 Tabellen; Community-Summen unverändert).

## Barrierefreiheit und Oberfläche

- Alarmseite: axe-core ohne Verstöße der Stufe „serious“/„critical“, Tastaturbedienung, Fokus nach „Bestätigen“,
  Statusmeldungen mit `role=status`, Fehler mit `role=alert`.
- Admin-Hinweis für Alarme: Kontrast, Schwere nicht nur über Farbe (Text „Fehler“, „Warnung“).

## Freigabe

| Gate | Kriterium |
|---|---|
| Gesamtlauf | alle Suiten grün auf PHP 8.4 und 8.5 |
| Datenbank | MariaDB-Lauf grün in der CI; MySQL-8.0-Lauf dokumentiert |
| Konsole | Ende-zu-Ende-Fälle grün gegen Testinstallation |
| Sicherheit | Fälle C1–C10 und A1–A8 aus [SECURITY-PRIVACY.md](SECURITY-PRIVACY.md) nachgewiesen |
| Übernahme | Gate-Punkte aus [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md) geschlossen oder angenommen |
| Release | Version, Schema, Manifeste, Changelog, Doku (`DOC/`) konsistent; Paketprüfung grün |
