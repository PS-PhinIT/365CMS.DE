# 365CMS Projektdokumentation | Core: Konsole (`cli.php`)

> **Stand:** 2027-01-01 | **Version:** 4.5.2 | **Status:** Stable

## English (summary)

`CMS/cli.php` is the command-line entry point of 365CMS (since 4.3.0). It runs only under the PHP CLI SAPI: a web request gets an empty 404 before any configuration is loaded, and `.htaccess` plus the nginx example block the file as well. Every command returns a run result with a stable exit code (0 ok, 1 error, 2 usage, 3 blocked, 4 denied, 75 busy). `--json` prints exactly one JSON object on STDOUT. Since 4.3.3 stray output (echo, print, displayed PHP warnings) from plugins and extensions is captured: with `--json` it never reaches STDOUT (warning plus `data.captured_output`), in text mode it appears as a warning on STDERR, with `--quiet` only in the log; `CMS_CLI_STRAY_OUTPUT = 'passthrough'` restores the old behaviour for text and quiet mode. Limits: a plugin that closes the output buffer itself or writes with `fwrite(STDOUT)` bypasses the capture; if a plugin ends the process with `exit`, the output is still captured, but STDOUT stays empty and the excerpt appears as a notice on STDERR. The console refuses to run as root unless `--allow-root` is given (since 4.3.2 also when the PHP extension `posix` is missing, exit 4 `root_unknown`), asks before destructive commands (or accepts `--yes`), and writes one audit entry `cli.<command>` for every writing or destructive command. While a core update is running, it ends with exit code 75 before loading the core. Since 4.3.4 the same happens, without time limit, while the swap journal `cache/.update-swap.json` of an aborted core update exists (`update_interrupted`); `php CMS/update-recover.php` (`--rollback` or `--forward`, CLI only, without core) resolves it. Since 4.3.3 a world-writable lock directory is refused (`lock_unavailable`; the message names the cause and the fix `chmod o-w`, `check` reports `lock_dir_insecure`; escape hatch `CMS_LOCK_ALLOW_WORLD_WRITABLE`), and `backup:restore` also ends with exit 75 while a database update holds the `schema` lock. Commands: `status`, `check`, `diagnose`, `maintenance:on|off`, `cache:clear`, `cache:opcache-reset`, `cron:run`, `cron:status`, `queue:status`, `queue:run`, `queue:release-stale`, `schema:status`, `schema:update`, `update:check`, `update:preflight`, `backup:create`, `backup:list`, `backup:verify`, `backup:offsite-retry`, `backup:restore`, `search:reindex`, `sitemap:regenerate`, `webhooks:deliver`, `retention:run`, `user:create`, `user:reset-password`, `user:unlock`, `user:mfa-reset`, `alerts:list`, `alerts:test`, `alerts:ack`, `alerts:resolve` (since 4.3.3, also `--source=plugin:<slug>`), `alerts:check`, `community:recount`, `media:repair-paths` (since 4.3.6). Passwords are never accepted as arguments: `--password-stdin` reads one line from STDIN. `php update.php` on the command line is an alias of `schema:status`/`schema:update` with unchanged output; since 4.3.2 it checks the update lock before touching the database (exit 75, `update_in_progress`), since 4.3.3 also the root check (exit 4, `--allow-root`) and, for a real run, the `schema` preflight (exit 3). After the files of a manual update are replaced, the first process that opens the database already creates missing tables and runs the migrations; `schema:status` then reports only the pending version, and `schema:update --backup` backs up the database and records the new version. Plugins add commands through the filter `cms_cli_commands` (`<namespace>:<action>`, own namespace only: core namespaces and core command names are rejected with a notice on STDERR); `php cli.php help plugins` lists them. The console loads the CMS for plugin commands only when the first word could be one, after the root check; `--no-plugins` turns them off (exit 4, `plugins_disabled`). Plugin commands go through the same checks, confirmation, preflight and audit as core commands. Since 4.3.4 `retention:run` knows every rule of the *Data retention* page, including the late-registered community, comment IP, mail and telemetry rules (for example `community.orphan_uploads`); before, they were missing on the console.

## Deutsch

### Aufruf

```bash
php CMS/cli.php <befehl> [argumente] [--option=wert] [--json] [--quiet] [--yes] [--no-plugins] [--allow-root]
```

```bash
php CMS/cli.php help [befehl]
php CMS/cli.php help plugins
```

- Die Konsole läuft nur unter der PHP-CLI. Ein Aufruf über den Webserver erhält 404 ohne Inhalt, noch bevor die Konfiguration geladen wird. Zusätzlich sperren `.htaccess` und das nginx-Beispiel in [../INSTALLATION.md](../INSTALLATION.md) die Datei (403). Seit 4.3.2 meldet ein Aufruf mit einem anderen PHP-Binary ohne Webserver (etwa `php-cgi` im Cron) auf STDERR, dass das CLI-Binary nötig ist, und endet mit Exit 1 statt stumm mit Exit 0.
- Die root-Sperre liest die effektive Benutzerkennung über die PHP-Erweiterung `posix`, ohne sie unter Linux aus `/proc/self/status`. Ist beides nicht möglich (außer unter Windows), kann die Konsole nicht prüfen, ob sie als root läuft, und endet seit 4.3.2 mit Exit 4 (`root_unknown`); `--allow-root` setzt sich bewusst darüber hinweg. Ohne `posix` ist `os_user` im Audit `unknown`.
- Das Arbeitsverzeichnis ist beliebig; Pfade gelten relativ zur Installation.
- Die Konsole lädt `config.php` wie `cron.php`. Fehlt `config/app.php`, endet sie mit einer Meldung auf STDERR und Exit 1, statt zum Installer umzuleiten.
- `help` und `--version` laden das CMS nicht. Sie funktionieren deshalb auch ohne Datenbank. Ausnahme: `help plugins` und die Hilfe zu einem Plugin-Befehl, denn Plugins melden ihre Befehle erst beim Laden an.

### Globale Optionen

| Option | Wirkung |
|---|---|
| `--json` | genau ein JSON-Objekt auf STDOUT; Fortschritt und Hinweise nur auf STDERR |
| `--quiet` | keine Ausgabe bei Erfolg; Fehler weiter auf STDERR |
| `--yes` | bestätigt zerstörende Befehle ohne Rückfrage |
| `--no-plugins` | lädt keine Plugins (Konstante `CMS_CLI_NO_PLUGINS`); Befehle aus Plugins stehen dann nicht zur Verfügung |
| `--allow-root` | erlaubt den Lauf als root |
| `--help`, `-h` | Hilfe zum Befehl |
| `--version` | `365CMS <Version> (Schema <v>)` |

Regeln für die Kommandozeile:

- Vor dem Befehl stehen nur globale Optionen. Optionen eines Befehls folgen ihm.
- Optionen werden als `--name=wert` oder `--name wert` angenommen. Ein Wert darf mit einem Bindestrich beginnen (`--limit -5`), aber nicht mit `--`.
- Die einzige Kurzform ist `-h`.
- `--` beendet die Optionen; alles danach ist Argument.
- Unbekannte Optionen, ein Wert an einer Option ohne Wert, ein fehlender Wert und ein Wert außerhalb der erlaubten Auswahl sind Benutzungsfehler.
- Stehen `--json` und `--quiet` zusammen, gilt `--json`.

### Exitcodes

| Code | `status` | Bedeutung |
|---|---|---|
| 0 | `ok` | erfolgreich, auch mit Warnungen |
| 1 | `error` | Ausführung fehlgeschlagen |
| 2 | `usage` | unbekannter Befehl, falsche Option, fehlendes Argument, fehlende oder abgelehnte Bestätigung |
| 3 | `blocked` | die Vorprüfung verweigert den Lauf (Speicher, Erweiterung, Schema, Wartung) |
| 4 | `denied` | Lauf als root ohne `--allow-root`, Plugin-Befehl mit `--no-plugins` |
| 75 | `busy` | Sperre belegt oder Core-Update läuft; später erneut versuchen (wie `cron.php`) |

Seit 4.3.3 gilt dasselbe für `php CMS/update.php` (0, 1, 3, 4, 75; JSON wie in 4.2).

### Fehlercodes des Rahmens

| Code | Status | Auslöser |
|---|---|---|
| `unknown_command` | `usage` | Befehl nicht vorhanden |
| `invalid_option` | `usage` | unbekannte Option oder Option eines Befehls vor dem Befehl |
| `invalid_value` | `usage` | Wert an einer Option ohne Wert oder außerhalb der erlaubten Auswahl |
| `missing_value` | `usage` | Option ohne den nötigen Wert, fehlende Pflichtoption, leere Eingabe bei `--password-stdin` |
| `missing_argument`, `unexpected_argument` | `usage` | Pflichtargument fehlt bzw. zu viele Argumente |
| `confirmation_required` | `usage` | zerstörender Befehl ohne Terminal und ohne `--yes` |
| `confirmation_declined` | `usage` | Rückfrage im Terminal verneint |
| `root_denied` | `denied` | Lauf als root ohne `--allow-root` |
| `root_unknown` | `denied` | seit 4.3.2: weder über die PHP-Erweiterung `posix` noch über `/proc/self/status` ist prüfbar, ob der Lauf als root erfolgt; ohne `--allow-root` abgelehnt |
| `echo_unavailable` | `usage` | seit 4.3.2: Passwortabfrage im Terminal, aber das Echo ließ sich nicht abschalten (`stty`); das Passwort wird dann nicht gelesen |
| `input_aborted` | `usage` | seit 4.3.2: Passwortabfrage im Terminal mit Strg+C abgebrochen; das Terminal wird wiederhergestellt |
| `plugins_disabled` | `denied` | möglicher Plugin-Befehl (eigener Namensraum) mit `--no-plugins` |
| `update_in_progress` | `busy` | Core-Update läuft (`cache/.update.lock`) |
| `restore_in_progress` | `busy` | Datenbank-Import von `backup:restore` läuft (seit 4.4.6) |
| `restore_interrupted` | `busy` | Datenbank-Import wurde abgebrochen (`cache/.restore-journal.json`, seit 4.4.6); `backup:restore` wiederholen |
| `update_interrupted` | `busy` | seit 4.3.4: Core-Update mitten im Tausch abgebrochen (`cache/.update-swap.json`); Sperre ohne Ablauf, bis `php CMS/update-recover.php` den Stand auflöst ([../admin/system-settings/UPDATES.md](../admin/system-settings/UPDATES.md#abbruch-und-wiederherstellung)) |
| `bootstrap_failed` | `error` | das CMS ließ sich nicht starten |
| `exception` | `error` | der Befehl hat eine Ausnahme geworfen |

Die Codes sind stabil. Neue Codes kommen hinzu, bestehende werden nicht umbenannt.

### JSON-Ausgabe

```json
{
  "command": "status",
  "status": "ok",
  "exit_code": 0,
  "message": "…",
  "data": {},
  "warnings": [],
  "errors": [],
  "duration_ms": 12,
  "cms_version": "4.3.0",
  "schema_version": "v27"
}
```

- `errors` enthält Objekte `{"code": "…", "message": "…"}`.
- `data` ist immer ein Objekt, auch wenn es leer ist.
- `message`, `warnings` und alle Werte in `data` laufen durch `Ops\Redactor`: Zugangsdaten, Tokens, E-Mail- und IP-Adressen erscheinen als `[entfernt]`. Das gilt auch im Textmodus.
- Bei einem laufenden Core-Update antwortet `cli.php`, ohne das CMS zu laden. Der Rahmen enthält dann nur `command` (leer), `status`, `exit_code`, `message`, `data`, `warnings`, `errors` und `duration_ms`, aber keine Versionsfelder.
- Felder werden nur ergänzt, nie umbenannt.
- Seit 4.3.3 (Audit 4.3 F7-3) fängt die Konsole Ausgaben ab, die am Ausgaberahmen vorbei entstehen: `echo`, `print`, angezeigte PHP-Warnungen oder `php://output`, etwa aus einem Plugin beim Laden des CMS oder in einem Plugin-Befehl. Mit `--json` erscheinen sie als Warnung „Unerwartete Ausgabe abgefangen (N Bytes …)“ und als Auszug in `data.captured_output` (Steuerzeichen ersetzt, redigiert, höchstens 2 048 Bytes); setzt der Befehl selbst ein Feld `captured_output`, bleibt seines. STDOUT trägt dann genau ein JSON-Objekt, sofern ein Plugin den Ausgabepuffer nicht selbst schließt (`ob_end_clean()` und Ähnliches; die Warnung nennt das, Ausgaben bis zur nächsten Prüfstelle können dann auf STDOUT stehen), nicht direkt auf STDOUT schreibt (`fwrite(STDOUT)`, `php://stdout`) und den Prozess nicht mit `exit` beendet (dann bleibt STDOUT leer, der Auszug steht als „Hinweis: …“ auf STDERR). Jede abgefangene Ausgabe steht außerdem im Log-Kanal `cli` („Unerwartete Ausgabe abgefangen.“).

Im Textmodus stehen Meldung und Daten auf STDOUT (`schlüssel: wert`), Warnungen als „Warnung: …“ und Fehler als „Fehler (code): …“ auf STDERR. Abgefangene Ausgaben (siehe oben) stehen seit 4.3.3 als „Warnung: Unerwartete Ausgabe abgefangen … Auszug: …“ auf STDERR (höchstens 500 Bytes), nicht mehr auf STDOUT; mit `--quiet` erscheinen sie nur im Log. Cron-Aufrufe der Form `php cli.php cron:run >/dev/null` sehen solche Warnungen deshalb auf STDERR (Cron-Mail); für stille Läufe `--quiet` verwenden. `define('CMS_CLI_STRAY_OUTPUT', 'passthrough');` in `config/app.php` stellt für Text- und Quiet-Modus das Verhalten bis 4.3.2 her (Ausgaben unverändert auf STDOUT), etwa für einen Plugin-Befehl, der sein Ergebnis mit `echo` schreibt; `--json` bleibt geschützt. Seit 4.3.2 ersetzt der Textmodus Steuerzeichen (Zeilenumbruch, Escape-Sequenzen, C1-Zeichen) in allen Ausgaben durch ein Leerzeichen, damit Werte aus Datenbank, Update-Quelle oder Plugins weder Zeilen vortäuschen noch das Terminal steuern; das JSON bleibt unverändert. `Ops\Redactor` maskiert seit 4.3.2 dieselben Zugangsdaten wie die Protokolle, darunter `Authorization: Basic …` und URLs mit leerem Benutzer (`redis://:passwort@host`).

### Ablauf eines Befehls

Ab Schritt 2 (sonst ab Schritt 3) liegt ein Ausgabepuffer der Konsole über dem Lauf (seit 4.3.3); er fängt Ausgaben neben `Output` ab (siehe [JSON-Ausgabe](#json-ausgabe)). Prüfstellen nach dem Start des CMS, nach dem Laden der Plugin-Befehle und nach dem Befehl öffnen ihn wieder, falls ein Plugin ihn geschlossen hat.

1. `cli.php` prüft die SAPI und die Update-Sperre `cache/.update.lock` (gleiche Regel wie `cron.php`: höchstens eine Stunde gültig). Erst danach lädt es Konfiguration und Autoloader.
2. Ist das erste Wort kein Core-Befehl, aber ein möglicher Plugin-Befehl (`<namensraum>:<aktion>` außerhalb der Core-Namensräume), oder heißt der Aufruf `help plugins`, prüft die Konsole zuerst die root-Sperre (Schritt 4), startet dann das CMS und fragt den Filter `cms_cli_commands` ab (siehe [Erweiterung durch Plugins](#erweiterung-durch-plugins)). Mit `--no-plugins` entfällt das.
3. Die Kommandozeile wird zerlegt; `--version` und die Hilfe werden ohne CMS beantwortet.
4. Läuft der Prozess als root und fehlt `--allow-root`, endet der Lauf mit Exit 4. Grund: Dateien, die der Befehl anlegt, gehörten sonst root und wären für PHP-FPM nicht beschreibbar. Die Hilfe ist auch als root erlaubt. Ohne PHP-Erweiterung `posix` liest die Konsole die Benutzerkennung unter Linux aus `/proc/self/status`; ist auch das nicht möglich, gilt seit 4.3.2 dasselbe (`root_unknown`).
5. Pflichtargumente und Pflichtoptionen werden geprüft.
6. Zerstörende Befehle fragen im Terminal nach (bestätigt mit „ja“, „j“, „yes“ oder „y“). Ohne Terminal und ohne `--yes` endet der Lauf mit `confirmation_required`.
7. Das CMS startet (`Bootstrap`), falls es nicht schon für Plugin-Befehle gestartet ist. Mit `--no-plugins` lädt der `PluginManager` keine Plugins.
8. Für die Dauer des Befehls ist der `OpsContext` `cli` aktiv. Audit-Einträge, die der Befehl selbst schreibt, erhalten so `source`, `os_user` und `command`. `os_user` ist der Benutzer des Prozesses (über `posix`); ohne `posix` steht dort seit 4.3.2 `unknown` statt des Besitzers von `cli.php`.

Eine Vorprüfung, die selbst scheitert, endet seit 4.3.2 wie eine Ausnahme im Befehl (Exit 1, `exception`, mit Audit-Eintrag). Sperrt eine Zeile der Vorprüfung wegen eines laufenden Core-Updates, endet der Befehl mit Exit 75 (`busy`, `update_in_progress`) statt Exit 3, wie `cli.php` selbst; das gilt auch, wenn andere Zeilen ebenfalls sperren (etwa zu wenig Speicherplatz). Die Meldung nennt alle Sperrgründe, ein bleibender Grund führt beim nächsten Lauf zu Exit 3. Wirft eine Einzelprüfung, nennt ihre Zeile den Log-Kanal `preflight`; dort stehen Klasse, Meldung und Fundstelle der Ausnahme.
9. Verlangt der Befehl eine Vorprüfung, läuft `Ops\Preflight` mit dessen Profil. Blockiert sie, endet der Lauf mit Exit 3, ohne dass der Befehl ausgeführt wird.
10. Wirft der Befehl eine Ausnahme, gibt die Konsole nur den Klassennamen aus. Die redigierte Meldung steht im Log-Kanal `cli` (`logs/cli-JJJJ-MM-TT.log`). Dort landen auch alle anderen Fehlschläge.

### Audit

Jeder schreibende oder zerstörende Befehl, der gestartet wurde, schreibt genau einen Eintrag über `AuditLogger`, auch wenn er fehlschlägt, die Vorprüfung ihn blockiert oder er selbst einen Benutzungsfehler meldet (etwa eine unbekannte Rolle). Benutzungsfehler vor dem Start (Optionen, Argumente, Bestätigung), die root-Sperre und ein gescheiterter Start des CMS erzeugen keinen Eintrag:

| Feld | Wert |
|---|---|
| Kategorie | vom Befehl festgelegt (Standard `system`) |
| Aktion | `cli.<befehl>`, z. B. `cli.cache:clear` |
| Schweregrad | `info`; `warning` bei zerstörenden Befehlen und bei Fehlschlägen |
| Benutzer | leer (kein Web-Konto) |
| Metadaten | `source` (`cli`), `os_user`, `command`, `options`, `arguments`, `status`, `code`, `exit_code`, `duration_ms`; dazu, was der Befehl über `auditMetadata()` ergänzt (bei `user:*` `target_user_id`) |

Werte sensibler Optionen stehen als `[entfernt]` im Eintrag, alle übrigen Werte laufen durch `Ops\Redactor`. Lesende Befehle schreiben keinen Audit-Eintrag.

### Befehle

`php CMS/cli.php help` listet die vorhandenen Befehle, `php CMS/cli.php help <befehl>` zeigt Argumente, Optionen und die Art. Art: **L** lesend, **S** schreibend (Audit-Eintrag), **Z** zerstörend (Bestätigung, Audit mit `warning`). Befehle aus Plugins zeigt `php CMS/cli.php help plugins`.

#### Betrieb und Diagnose

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `status` | L | `--exit-on=warning\|error` | Version, Schema, Wartungsmodus, Update-Sperre, letzter Cron-Lauf (seit 4.3.6 mit `cron.last_root_run_at` und Warnung nach einem Lauf als root), Mail-Warteschlange, letzte Sicherung und Offsite-Kopien, freier Speicher, offene OPcache-Marke (`opcache_reset_pending`) und seit 4.3.2 das Ergebnis des letzten Resets im Webserver (`opcache_reset_last`: Zeit, `ok`, `reason`, `sapi`). Befunde stehen in `warnings`, die Gesamtstufe in `data.level` (`ok`, `warning`, `error`). `data.schema`: `installed`, `target`, `update_required` (Schema oder Versionsstand offen), `downgrade` (seit 4.3.2). Seit 4.3.3 `data.community_recount` (`hint`, `last_run`): Bei eingeschaltetem Community-Modul und Beiträgen aus einer Version vor 4.3.0 steht die Warnung „Community-Zähler neu berechnen: …“ in `warnings`, bis ein vollständiger `community:recount` gelaufen ist, der Hinweis unter *Community → Übersicht* ausgeblendet wurde oder `CMS_COMMUNITY_RECOUNT_HINT` auf `false` steht ([INSTALLATION](../INSTALLATION.md)); mit `--exit-on=warning` endet `status` bis dahin mit Exit 1. Seit 4.3.5 `data.update_leftovers`: Arbeitsverzeichnisse abgebrochener Updates (`365cms_upd_stage_*`, `365cms_upd_backup_*`) älter als 6 Stunden, je mit `name`, `kind`, `age_hours` und `has_files`, dazu eine Warnung; ein offenes Tauschjournal meldet die Konsole schon vor jedem Befehl (Exit 75, `update_interrupted`) |
| `check` | L | `--exit-on=warning\|error` | Vorprüfung `general`: PHP, Datenbank, Erweiterungen, Schreibrechte, Sperrverzeichnis, Dateisystem der Sperren, Besitzer, Schema, Update-Sperre, seit 4.3.6 gesicherte `.htaccess` nach einem Core-Update (`htaccess_backup`, Hinweis `htaccess_customized`) und Cron-Benutzer (`cron_user`, Hinweis `cron_as_root` nach einem Cron-Lauf als root). Blockiert eine Zeile, endet der Befehl mit Exit 3 (siehe unten) |
| `diagnose` | L | `--output=<datei>` | redigierter Diagnosebericht wie *Website-Zustand → Systeminfo → Diagnosebericht exportieren*, als JSON. Mit `--output` in eine neue Datei außerhalb des CMS-Verzeichnisses (Rechte `0600` ab dem Anlegen; eine vorhandene Datei oder ein Symlink wird nicht überschrieben), sonst auf STDOUT. Ein Ziel im CMS-Verzeichnis lehnt der Befehl seit 4.3.2 mit Exit 2 (`output_in_webroot`) ab, auch über relative Pfade, `..` oder Symlinks; ein fehlendes Zielverzeichnis ergibt Exit 1 (`output_unwritable`). Nach dem Anlegen prüft der Befehl, ob der Pfad noch die eben angelegte Datei benennt (Gerät und Inode); wurde er inzwischen gegen einen Symlink oder eine fremde Datei getauscht oder trägt die Datei mehr Rechte als `0600` (etwa durch eine Default-ACL im Zielverzeichnis), endet er ebenfalls mit `output_unwritable`. Er löscht dann nur die eigene Datei und ändert an fremden Dateien weder Inhalt noch Rechte. Wer STDOUT umleitet, wählt das Ziel selbst und legt es ebenfalls außerhalb des CMS-Verzeichnisses an |
| `maintenance:on` | S | `--message=<text>` | Wartungsmodus einschalten, optional mit Wartungsnachricht (erlaubt: `p`, `strong`, `em`, `br`) |
| `maintenance:off` | S | – | Wartungsmodus ausschalten |

**`check` und die Sperren** (seit 4.3.2): Die Zeile `locks` blockiert, wenn sich das Sperrverzeichnis nicht anlegen oder beschreiben lässt (`lock_dir_unusable`; dann laufen Cron, Mail-Warteschlange, Sicherung und Datenbank-Update ohnehin nicht). Seit 4.3.3 blockiert sie auch ein für alle beschreibbares Sperrverzeichnis (`lock_dir_insecure`, auch mit Sticky-Bit): Aufgaben mit Sperre lehnen es ab, statt dort Sperrdateien anzulegen (Abhilfe `chmod o-w`, Übergang `CMS_LOCK_ALLOW_WORLD_WRITABLE` = true in `config/app.php`, dann nur Hinweis). Gehört das Verzeichnis dem PHP-Benutzer und hat kein Sticky-Bit, entzieht die erste Aufgabe mit Sperre das Schreibrecht für alle selbst (0777 → 0775). `check` selbst ändert keine Rechte. Als Hinweis `lock_permissions` meldet sie ein Verzeichnis ohne Gruppenschreibrecht sowie Sperrdateien ohne Gruppenschreibrecht, in einer anderen Gruppe als das Verzeichnis oder nicht beschreibbar (geprüft werden höchstens 200 Dateien). `lock_running` meldet als Hinweis `lock_overdue` eine Sperre, die länger als vorgesehen gehalten wird (Name, Startzeit, PID, Host); gebrochen wird sie nie. Seit 4.3.3 meldet der Prüfer `locks` eine Sperre, die länger als `alerts.lock_overdue_percent` Prozent ihrer vorgesehenen Laufzeit gehalten wird (Standard 200 %, also das Doppelte; `0` = aus), als Alarm `ops.lock_overdue:<name>` (siehe [MONITORING.md](../admin/system-settings/MONITORING.md#prüfer)). `lock_fs` liest `/proc/mounts` und meldet als Hinweis `lock_on_network_fs`, wenn das wirksame Sperrverzeichnis auf NFS oder SMB liegt; ohne `/proc/mounts` steht die Zeile auf `info`. `owners` nennt die Besitzer von `cache/`, `uploads/` und dem Sicherungsverzeichnis, warnt aber nicht (root:www-data mit Gruppenschreibrecht ist eine gültige Einrichtung). Mit `--exit-on=warning` bestimmen auch diese Hinweise den Exitcode.

**Ampel mit `--exit-on`** (für Monitoring-Agenten): Der Exitcode ist dann 2 bei Fehlern, 1 bei Warnungen (nur mit `--exit-on=warning`), sonst 0. `status` im JSON bleibt `ok`, `exit_code` zeigt die Ampel. Als Fehler zählen bei `status` ein ausstehendes Datenbank-Update (seit 4.3.2 auch, wenn nur der Versionsstand offen ist; Meldung wie bei `schema:status`), ein Downgrade (Datenbank-Schema oder gespeicherte Core-Version neuer als der Code), ein laufendes Core-Update und weniger als 1 GB freier Speicher. Nach dem Tausch der Dateien eines Updates zeigt `status --exit-on=error` deshalb Rot, bis `schema:update` gelaufen ist. Als Warnungen zählen der Wartungsmodus, ein fehlgeschlagener oder seit zwei Stunden fehlender stündlicher Cron-Lauf, eine seit über einer Stunde wartende Mail, endgültig abgebrochene Mails, eine fehlende oder über 24 Stunden alte Sicherung, fehlgeschlagene Offsite-Kopien, weniger als 2 GB freier Speicher und seit 4.3.2 ein abgelehnter OPcache-Reset im Webserver.


#### Cache

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `cache:clear` | S | `--scope=all\|pages\|assets` | Seiten-Cache und optimierte Assets wie in der Admin-Toolbar (Standard `all`) |
| `cache:opcache-reset` | S | – | hinterlegt die Marke `opcache-reset.request` im Sperrverzeichnis; der nächste Web-Aufruf leert den OPcache von PHP-FPM bzw. mod_php einmal und löscht die Marke. Seit 4.3.2 hält er das Ergebnis in `opcache-reset.result` fest (`reset`, `not_loaded`, `disabled`, `refused`); der Befehl löscht vorher ein altes Ergebnis. Liegt an der Stelle der Marke ein symbolischer Link, endet er mit `marker_unwritable` |

Die Konsole hat einen eigenen OPcache. `opcache_reset()` auf der Konsole leerte nicht den Cache des Webservers; deshalb leert `cache:clear` den OPcache nie, und `cache:opcache-reset` arbeitet über die Marke. `status` zeigt eine noch nicht abgeholte Marke (`opcache_reset_pending`). Seit 4.3.2 zeigt `status` auch, wie der letzte Reset im Webserver ausging (`opcache_reset_last`). Ist OPcache dort nicht geladen (`not_loaded`) oder ausgeschaltet (`disabled`), gibt es nichts zu leeren, das gilt als in Ordnung. Lehnt PHP den Reset ab (`refused`, meist `opcache.restrict_api`), warnt `status`, bis eine neue Marke hinterlegt ist. Die Marke wird auch dann eingelöst: Die Ursache liegt in der Konfiguration, ein Versuch bei jedem Aufruf brächte nichts. Teilen sich mehrere PHP-FPM-Pools oder Webserver ein Sperrverzeichnis, leert nur der erste.

#### Cron und Mail-Warteschlange

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `cron:run` | S | `--task=<aufgabe>`, `--limit=1..100`, `--force` | derselbe Lauf wie `cron.php` (Aufgaben `all`, `mail-queue`, `hourly`, `daily`, `feeds` oder ein `cms_cron_*`-Hook), Quelle `cli.php`; belegte Sperre ergibt Exit 75 |
| `cron:status` | L | – | Zeitplan des stündlichen Laufs, letzter Lauf, nächste Fälligkeit, Status und Aufgabe des letzten Laufs, gerade gehaltene Sperren `cron` und `mail-queue` |
| `queue:status` | L | – | Einträge je Status, ältester offener Eintrag, endgültig abgebrochene Einträge (`error_category` `stale_lock`) |
| `queue:run` | S | `--limit=1..100` | fällige Mails versenden, unter der Sperre `mail-queue` wie Cron und der Knopf in den Mail-Einstellungen; belegt → Exit 75 |
| `queue:release-stale` | S | – | seit über 15 Minuten hängende Einträge freigeben; ohne verbleibende Versuche gelten sie als endgültig fehlgeschlagen |

#### Datenbank und Update

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `schema:status` | L | `--exit-on=warning\|error` | installierte und Ziel-Version von Core und Schema, ob ein Datenbank-Update aussteht, fehlende Tabellen, Spalten und Indizes (`data.schema`). Die Meldung nennt, was offen ist: den Schema-Stand (`v27 → v28`), ein unvollständiges Schema (`Schema v28 unvollständig`) oder nur den Versionsstand (`Version 4.2.0 → 4.3.0, Schema v28`). Ein ausstehendes Update ist eine Warnung, ein Downgrade (Datenbank neuer als der Core) ein Fehler der Ampel. Bei einem Downgrade mit gleichem Schema nennt die Meldung die Version (`Version 4.3.2 > 4.3.1, Schema v28`) |
| `schema:update` | S | `--backup` | Datenbank-Update wie *Updates → Datenbank-Update*, unter der Sperre `schema` (seit 4.3.3 auch von Wiederherstellung, Start-Migration und Diagnose-Reparatur genutzt) und mit der Vorprüfung `schema` (Speicher, Schreibrechte, Update-Sperre, Hinweis ohne frische Sicherung). `--backup` legt vorher eine Datenbanksicherung an; scheitert sie, bleibt das Schema unverändert (`backup_failed`). `data` enthält den Stand vorher und nachher und den Namen der Sicherung |
| `update:check` | L | `--refresh` | sucht nach einem Core-Update (Marketplace, sonst GitHub) wie *Updates*: installierte und neueste Version, `critical`, Erscheinungsdatum, ob die automatische Installation möglich ist, Anforderungen an PHP und Core. `--refresh` übergeht den Zwischenspeicher. Ein kritisches Update erscheint als Warnung. Seit 4.3.2 muss die gemeldete Version die Form `x.y.z` haben (ein vorangestelltes `v` fällt weg); sonst endet der Befehl bei verfügbarem Update mit Exit 1 (`update_version_invalid`) und `latest_version` ist `null` Antwortet keine Update-Quelle, endet der Befehl seit 4.4.4 mit Exit 1 und `update_source_unreachable` |
| `update:preflight` | L | `--exit-on=warning\|error` | dieselbe Vorprüfung wie die Update-Seite: Profil `update` und die Paketprüfung des Core (Signatur, Zielverzeichnisse, Anforderungen, letzte Sicherung). Die Zeilen des Pakets beginnen mit `core.`, die Signaturzeile heißt `signing`. Sperrt eine Zeile, endet der Befehl mit Exit 3 und deren Code |

Ein Core-Update installiert die Konsole nicht ([D43-08](../../DOC_PLAN/v4/4.3-DECISIONS.md#d43-08--update-und-wiederherstellung-über-die-konsole)); das bleibt der Update-Seite vorbehalten.

| Ergebnis von `schema:update` | Status | Exit |
|---|---|---|
| Update abgeschlossen | `ok` | 0 |
| ein anderes Datenbank-Update, eine Wiederherstellung (seit 4.3.3, Meldung „Eine Wiederherstellung läuft bereits …“; mit `--backup` endet schon die Sicherung mit „Ein Backup oder eine Wiederherstellung läuft bereits …“) oder eine Tabellenreparatur hält die Sperre `schema` | `busy`, `lock_active` | 75 |
| Datenbank neuer als der Core | `blocked`, `schema_downgrade` | 3 |
| Vorprüfung sperrt (z. B. `disk_low`, `update_in_progress`) | `blocked` | 3 |
| Migration gescheitert | `error`, `schema_update_failed` | 1 |
| Sperrdatei nicht anlegbar | `error`, `lock_unavailable` | 1 |

**Ablauf nach dem Tausch der Dateien** (Update von Hand, geprüft von 4.2.0 auf 4.3.0 gegen MariaDB 10.11 und MySQL 8.0): Schon der erste Prozess, der die Datenbank öffnet (ein Web-Aufruf, der Cron oder ein Konsolenbefehl wie `schema:status`), legt fehlende Tabellen an und führt die Migrationen aus, seit 4.3.3 unter der Sperre `schema` (hält sie ein Datenbank-Update oder eine Wiederherstellung, überspringt dieser Prozess die Migration und ein späterer holt sie nach; `CMS_SCHEMA_BOOTSTRAP_LOCK` = false schaltet das ab); danach meldet `schema:status` nur noch den offenen Versionsstand. `schema:update --backup` sichert die Datenbank, prüft das Schema vollständig und setzt den Versionsstand; ein zweiter Lauf ändert nichts. Empfohlen ist deshalb: Wartungsmodus an (ab 4.3 mit `maintenance:on`, unter 4.2 auf der Admin-Seite, denn 4.2 hat noch keine Konsole), Dateien tauschen, `schema:update --backup`, `check`, Wartungsmodus aus. `--version` lädt das CMS nicht und ändert nichts.

**`update.php` ohne Datenbank (seit 4.4.6):** JSON mit `success: false`, `error_code: bootstrap_failed`, Exit 1; im Web 503 mit `Retry-After`. `cron.php` meldet den Ausfall auf der Konsole auch ohne `--json` über STDERR (Exit 1).

**`update.php` auf der Konsole** ist seit 4.3.0 ein Alias: `php CMS/update.php --status` (oder `--dry-run`) entspricht `schema:status`, `php CMS/update.php` entspricht `schema:update`. Die Ausgabe (JSON mit `success`, `message`, `before`, `after`) bleibt wie in 4.2; Exitcodes 0, 1, 75, seit 4.3.3 auch 3 und 4 (siehe unten). Seit 4.3.2 prüft `update.php` vor jedem Datenbankzugriff die Update-Sperre `cache/.update.lock`: Während eines Core-Updates endet es auf der Konsole mit Exit 75 und JSON mit `success` false und `error_code` `update_in_progress` (auch mit `--status`, denn schon das Öffnen der Datenbank kann das Schema anheben), im Web mit 503. Seit 4.3.3 gilt vor dem Öffnen der Datenbank die root-Sperre wie in `cli.php` (Exit 4, `root_denied` bzw. `root_unknown`, auch mit `--status`; bewusst übergehen mit `--allow-root`), und der Lauf prüft vorher die Vorprüfung `schema` (Exit 3 mit deren Code, z. B. `path_not_writable`; 75 bei laufendem Core-Update). Dann enthält das JSON zusätzlich `error_code`, `before` und `after` sind leer; Hinweise der Vorprüfung (z. B. „Letzte Sicherung …“) stehen auf STDERR mit dem Präfix `365CMS: Hinweis:`. Deshalb als Benutzer des Webservers starten (`sudo -u www-data php CMS/update.php`) oder `cli.php schema:update` verwenden. Neu ist, dass der Lauf wie `schema:update` den Audit-Eintrag `cli.schema:update` schreibt (Metadatum `entry` = `update.php`) und alle Einträge die Quelle `cli` tragen. Für neue Skripte ist `cli.php schema:update --json` gedacht.

#### Sicherung

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `backup:create` | S | `--type=full\|database`, `--offsite` | Voll- (Standard) oder Datenbanksicherung wie *Werkzeuge → Backups*, unter der Sperre `backup` und mit der Vorprüfung `backup` (unter 1 GB freiem Speicher im Sicherungsverzeichnis: Exit 3, `disk_low`). Ist die Offsite-Kopie eingeschaltet, lädt sie wie im Admin automatisch hoch. `--offsite` verlangt die Kopie: Fehlt sie danach, lädt der Befehl selbst hoch, auch wenn das automatische Kopieren aus ist. Scheitert das (`offsite_not_configured`, `offsite_failed`), endet er mit Exit 1, die lokale Sicherung bleibt. Hält eine andere Sicherung oder Wiederherstellung die Sperre `backup`, endet er nach der lokalen Sicherung mit Exit 75 (`lock_active`, seit 4.3.2); die Kopie holt `backup:offsite-retry` (oder der tägliche Cron) nach. `data`: `name`, `type`, `size_bytes`, `encrypted`, `offsite` |
| `backup:list` | L | `--limit=1..100` | Sicherungen, neueste zuerst (Standard 25): Name, Art, Zustand (`ok`, `incomplete` bei fehlendem oder verlinktem Teil, `pending`), Zeitpunkt, Alter in Stunden, Größe, verschlüsselt, Core-Version, Offsite-Stand (`uploaded`, `pending`, `failed`, `deleted`, `disabled`). Unvollständige Sicherungen erscheinen als Warnung. Pfade gibt der Befehl nicht aus |
| `backup:verify` | L | `<name>`, `--no-restore-test` | Prüfung wie *Werkzeuge → Backups → Prüfen*: Manifest, SHA-256 je Datei, Entschlüsselbarkeit, wichtige Tabellen im Dump und eine Probe-Wiederherstellung in eine temporäre Datenbank (braucht das Recht `CREATE DATABASE`; ohne es nur ein Hinweis). Abweichende Zeilenzahlen gegenüber dem aktuellen Stand sind ein Hinweis, eine sperrende Prüfung ergibt Exit 1 (`backup_invalid`), eine unbekannte Sicherung `backup_not_found`. `--no-restore-test` lässt die Probe-Wiederherstellung aus |
| `backup:offsite-retry` | S | – | ausstehende und fehlgeschlagene Offsite-Kopien nachholen wie der tägliche Cron (höchstens drei Versuche je Sicherung). Hält eine Sicherung oder Wiederherstellung die Sperre `backup`: Exit 75. Schlägt eine Kopie fehl: Exit 1 (`offsite_failed`). Ist Offsite aus, endet der Befehl ohne Wirkung mit Exit 0 |
| `backup:run-due` | S | – | seit 4.4.0: fällige Sicherungen des [Zeitplans](../admin/system-settings/BACKUP.md#zeitplan) erstellen, prüfen und aufräumen wie der stündliche Cron, ohne dessen Zeitlimit. Nichts fällig oder kein Zeitplan: Exit 0. Läuft schon eine Sicherung: Exit 75. Scheitert eine: Exit 1; `data.results` nennt je Art Stand, Name und gelöschte Sicherungen |

#### Plugins

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `files:verify` | S | `--online` | seit 4.4.3: Dateien gegen die Prüfsummen des Release prüfen ([SECURITY-AUDIT.md](../admin/security/SECURITY-AUDIT.md#dateien-gegen-das-release-prüfen-seit-443)), Ergebnis speichern und Alarm melden. Exit 1 bei Abweichungen, 0 ohne Prüfsummenliste (Git). `--online` vergleicht zusätzlich die Liste mit dem veröffentlichten Wert |
| `sbom:export` | L | – | seit 4.4.3: Stückliste der mitgelieferten Bibliotheken als CycloneDX 1.6 ausgeben; mit `--json` unter `data.sbom` ([DIAGNOSE.md](../admin/diagnose/DIAGNOSE.md#stückliste-sbom-seit-443)) |
| `plugin:list` | L | – | seit 4.4.3: eingeschaltete Plugins mit Pause (`paused`, `paused_since`, `reason`) und letztem Absturz (`last_crash`, `last_error`); Zeiten in UTC |
| `plugin:pause` | S | `<plugin>` | seit 4.4.3: Plugin pausieren wie *Plugins → Pausieren* ([Fehlerschutz](../admin/plugins/PLUGINS.md#fehlerschutz-und-abgesicherter-modus-seit-443)). Mit `--no-plugins` auch, wenn ein Plugin die Konsole am Start hindert. Nicht eingeschaltet: Exit 1 |
| `plugin:resume` | S | `<plugin>` | seit 4.4.3: Pause aufheben |
| `plugin:emergency-link` | S | – | seit 4.4.3: Einmal-Link in den abgesicherten Modus ohne Plugins, zwei Stunden gültig. Der Link steht nur in der Ausgabe (mit `--json` auf STDERR), nicht im Audit-Log, und meldet niemanden an |

| `backup:restore` | Z | `<name>`, `--yes`, `--keep-maintenance`, `--allow-newer` | Sicherung einspielen wie *Werkzeuge → Backups → Wiederherstellen*, als Notfallweg, wenn das Web nicht mehr läuft ([D43-08](../../DOC_PLAN/v4/4.3-DECISIONS.md#d43-08--update-und-wiederherstellung-über-die-konsole)). Ablauf und Ergebnisse siehe unten |

**`backup:restore` im Einzelnen:**

1. Benutzungsfehler (ohne `--yes`, ohne oder mit ungültigem Namen) enden vor dem Start des CMS mit Exit 2.
2. Vorprüfung `backup` (freier Speicher für den Rollback-Snapshot, Schreibrechte, Update-Sperre).
3. Stammt die Sicherung von einer neueren Core-Version, endet der Befehl mit Exit 3 (`backup_newer`): Die
   Datenbank wäre danach neuer als der Code. `--allow-newer` übergeht das bewusst.
4. Ist die Sperre `backup` belegt oder (seit 4.3.3) die Sperre `schema` (ein Datenbank-Update läuft), endet der
   Befehl mit Exit 75 (`lock_active`, `data.lock` nennt die Sperre), ohne den Wartungsmodus anzufassen (seit 4.3.2,
   auch mit `--keep-maintenance`). Sonst wird der Wartungsmodus eingeschaltet, dann läuft
   `BackupService::restoreBackup()` unter den Sperren `backup` und (seit 4.3.3) `schema`; ein gleichzeitiges
   Datenbank-Update endet währenddessen sofort mit Exit 75: Prüfsummen und Entschlüsselung vor jeder Änderung,
   danach ein Rollback-Snapshot (Vollsicherung des Stands mit eingeschalteter Wartung), dann der Import. Scheitert der
   Datenbank-Import, spielt der Dienst den Snapshot zurück. Der Snapshot trägt seit 4.3.2 im Manifest `rollback_for`
   (Name der eingespielten Sicherung) und löst keine Offsite-Kopie, Aufbewahrung oder Entwarnung aus (kein
   `cms_backup_created`, auch nicht beim täglichen Nachholen).
5. Der Import überschreibt `cms_settings` und damit den Schalter des Wartungsmodus. Seit 4.3.1 sperrt
   `cache/.update.lock` während des Datenbank-Imports Website, Cron und Konsole (Antwort 503 bzw. Exit 75, vor jedem
   Datenbankzugriff); direkt nach dem Import stellt der Dienst den Wartungsmodus von vorher wieder her, bevor das
   Datei-Archiv folgt. Am Ende setzt der Befehl ihn ausdrücklich: an, wenn er vor dem Befehl an war oder
   `--keep-maintenance` gesetzt ist, sonst aus. Bricht der Prozess während des Imports hart ab, bleibt seit
   4.4.6 `cache/.restore-journal.json` liegen und sperrt ohne Ablauf; frei sind dann nur `status`, `backup:list`,
   `backup:verify`, `backup:restore` und `help`. Ein erneuter Lauf verwendet den Snapshot des ersten weiter
   (siehe [BACKUP.md](../admin/system-settings/BACKUP.md#wiederherstellung)).
6. Weicht das Schema danach vom Core ab (ältere Sicherung), erscheint der Hinweis, `schema:update` auszuführen.
7. Seit 4.3.6 spielt der Import nur Tabellen mit dem Präfix dieser Installation ein. Enthält eine ältere Sicherung
   Tabellen anderer Anwendungen in derselben Datenbank, bleiben diese unverändert; eine Warnung nennt sie, `data.skipped_tables`
   listet sie. Anweisungen, die Dumps dieses CMS nicht schreiben (z. B. `USE andere_db`, `DROP DATABASE`, Trigger), werden
   ebenfalls übersprungen und dort genannt (siehe [BACKUP.md](../admin/system-settings/BACKUP.md#wiederherstellung)).

| Ergebnis | Status, Code | Exit | Wartungsmodus danach |
|---|---|---|---|
| wiederhergestellt; `data`: `name`, `restored_database`, `restored_files`, `restored_private` (seit 4.4.6), `rollback_backup`, `skipped_tables` (seit 4.3.6), `maintenance` | `ok` | 0 | wie vorher bzw. `--keep-maintenance` |
| Sicherung unbekannt | `error`, `backup_not_found` | 1 | unverändert |
| neuere Core-Version | `blocked`, `backup_newer` | 3 | unverändert |
| Sperre `backup` oder (seit 4.3.3) `schema` belegt | `busy`, `lock_active` | 75 | unverändert (nicht umgeschaltet, auch mit `--keep-maintenance`) |
| abgewiesen vor jeder Änderung (unvollständig, Symlink-Teil, Prüfsumme, Entschlüsselung, kein Snapshot) | `error`, `restore_rejected` | 1 | wie vorher |
| Import gescheitert, Snapshot zurückgespielt | `error`, `restore_rolled_back` | 1 | wie vorher |
| Import und Rückfall gescheitert | `error`, `rollback_failed` | 1 | **bleibt an**; Snapshot aus der Meldung von Hand einspielen |
| Datenbank eingespielt, Datei-Archiv nicht | `error`, `files_restore_failed` | 1 | **bleibt an** |

Der Audit-Eintrag `cli.backup:restore` (Schweregrad `warning`) entsteht nach dem Import und steht deshalb in der
wiederhergestellten Datenbank; er nennt Sicherung, Rollback-Snapshot und die eingespielten Bestandteile.
Einträge, die zwischen dem Anlegen der Sicherung und der Wiederherstellung geschrieben wurden, sind mit dem Import
ersetzt; sie stehen nur noch im Rollback-Snapshot. Seiten-Cache und Suchindex folgen dem Import nicht von selbst:
danach `cache:clear` und bei Bedarf `search:reindex`.

```bash
sudo -u www-data php CMS/cli.php backup:restore database_backup_2026-12-14_02-00-00 --yes --keep-maintenance
```

#### Suche, Sitemap und Webhooks

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `search:reindex` | S | `--max-seconds=1..86400` | Neuaufbau des Suchindex wie *Werkzeuge → Suchindex → Neu aufbauen*: derselbe Auftrag (`search_index_rebuild`), dieselben Schritte. Läuft schon ein Neuaufbau (auch aus dem Admin), setzt der Befehl ihn fort (`resumed`). Arbeitet gerade ein anderer Vorgang am Auftrag, wartet er bis zu 150 Sekunden, dann Exit 75 (`job_busy`). Mit `--max-seconds` endet er nach dem Budget mit Exit 0 und der Warnung `budget_exhausted`; der nächste Aufruf macht weiter (derselbe Auftrag, `resumed: true`; bereits geschriebene Aufbau-Dateien bleiben erhalten, kein Dokument wird doppelt indexiert). Abgebrochen: `job_cancelled`, gescheitert: `job_failed` (Exit 1). `data`: `job_id`, `status`, `processed`, `total`, `failed`, `resumed`, bei erschöpftem Budget zusätzlich `budget_exhausted: true` |
| `sitemap:regenerate` | S | – | Sitemap-Bundle neu schreiben wie *Sitemap neu generieren* im SEO-Bereich (`sitemap.xml` und die Teil-Sitemaps im Web-Root, seit 4.3.6 über 25 000 Einträgen je Abschnitt nummeriert wie `posts-1.xml`, `posts-2.xml`; ist der Web-Root nicht beschreibbar, unter `cache/sitemap-bundle/`). `data.files` nennt Dateinamen und Größen, keine Pfade. Scheitert es: `sitemap_failed` (Exit 1). Audit-Kategorie `setting` |
| `webhooks:deliver` | S | `--max-seconds=1..86400` | fällige Webhook-Zustellungen senden wie der Cron, in Durchgängen zu höchstens 50 Zustellungen und 20 Sekunden, bis nichts mehr fällig ist (höchstens 500 Durchgänge). Fehlgeschlagene und aufgegebene Zustellungen sind Warnungen, kein Fehler des Laufs. Mit `--max-seconds` endet er nach dem Budget mit `budget_exhausted`; seit 4.3.4 hält er die Grenze bis auf etwa 1 Sekunde ein (das Zeitlimit einer Zustellung ist höchstens das Restbudget, ein gestörter Empfänger bekommt je Durchgang nur einen Fehlversuch). `data`: `delivered`, `failed`, `dead`, `budget_exhausted` |

`budget_exhausted` ist die einzige Warnung mit festem Text: Skripte erkennen daran, dass der Lauf nicht fertig ist,
aber sauber beendet wurde. Beispiel für einen großen Index bei einem Hoster, der Prozesse nach fünf Minuten beendet
(die Schleife endet, sobald der Neuaufbau fertig ist oder scheitert):

```bash
while php CMS/cli.php search:reindex --max-seconds=240 --json | grep -q '"budget_exhausted"'; do sleep 5; done
```

#### Datenaufbewahrung

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `retention:run` | S | `--rule=<schlüssel>`, `--dry-run` | Löschfristen anwenden wie die Seite *Löschfristen* (`/admin/data-retention`): ohne `--rule` alle Regeln (wie der tägliche Cron und *Alle Regeln jetzt ausführen*), mit `--rule` eine (wie *Jetzt ausführen*). Die Schlüssel sind die der Seite, z. B. `page_views`, `not_found_logs`, `log_files`, `lock_files` (seit 4.3.2: freie Sperrdateien, 30 Tage unbenutzt; seit 4.3.3 nur die von 365CMS, fremde Dateien bleiben und werden im Protokoll `retention` gemeldet), `audit_log`, `security_log`, seit 4.3.4 auch die erst spät angemeldeten Regeln der Community (z. B. `community.orphan_uploads`, `community.ip_hash`), der Kommentar-IPs (`comment_ips`), der Mail-Warteschlange und des Mail-Protokolls (`mail_queue`, `mail_log`) und der Feature-Telemetrie (`feature_usage`); vorher kannte die Konsole sie nicht, und der Lauf ohne `--rule` ließ sie aus. Ein unbekannter Schlüssel ist ein Benutzungsfehler und nennt die bekannten. `--dry-run` zählt nur, was fällig wäre (`data.due`). Belegte Sperre `retention`: Exit 75. Lässt sich die Sperrdatei nicht anlegen (Schreibrechte im Sperrverzeichnis, seit 4.3.3 auch ein für alle beschreibbares Verzeichnis; die Meldung nennt die Ursache), seit 4.3.2 Exit 1 (`lock_unavailable`); nichts gelöscht. Scheitert eine Regel: Exit 1 (`rule_failed`), die übrigen laufen trotzdem. `data`: `deleted` je Regel, `total`, seit 4.4.6 zusätzlich `rules` (Liste aus `rule` und `count`; in `deleted` und `due` schwärzt die Ausgabe Zähler, deren Regelname wie ein Geheimnis aussieht) |

#### Konten

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `user:create` | S | `--username`, `--email`, `--role`, `--password-stdin` | Konto anlegen wie in der Benutzerverwaltung, Status aktiv. Benutzername, Adresse und `--password-stdin` sind Pflicht, `--role` hat den Standard `member`; eine unbekannte Rolle ist ein Benutzungsfehler und nennt die vorhandenen. Passwort-Richtlinie wie im Admin: ein zu schwaches Passwort ergibt Exit 1 (`password_policy`) ohne Konto. Vergebener Name oder vergebene Adresse: `username_exists`, `email_exists` |
| `user:reset-password` | S | `--user`, `--password-stdin` oder `--send-link` | genau eines der beiden Verfahren. `--password-stdin` setzt das neue Passwort (Richtlinie und Verlauf wie im Admin). `--send-link` sendet den Link zum Zurücksetzen wie *Passwort vergessen*, aber an ein bekanntes Konto und ohne die Drosselung des öffentlichen Formulars; nur für aktive und unbestätigte Konten (`user_inactive`). Lässt sich die Mail nicht übergeben: `reset_link_failed` (Exit 1). Seit 4.4.6 abgelehnt für Konten, deren Passwort das Verzeichnis (LDAP) verwaltet: `directory_account` (Exit 1) |
| `user:unlock` | S | `--user` oder `--ldap=<name\|DN>`, `--ip=<adresse>` | Anmeldesperre eines Kontos aufheben: Fehlversuche je Konto, Fehlversuche des zweiten Faktors und seit 4.3.2 die Sperre je Verzeichniskonto der Anmeldung mit Firmenkonto (DN aus `ldap_dn`, Benutzername, Adresse). Seit 4.3.3 hebt `--ldap=<anmeldename\|mail\|DN>` die Sperre je Verzeichniskonto auch ohne lokales Konto auf (gesperrte erste Anmeldung): Einen Namen oder eine Adresse löst der Befehl über das Verzeichnis zum DN auf (Dienstkonto und `LDAP_FILTER` wie die Anmeldung; braucht die PHP-Erweiterung `ldap` und Netzzugang zum Verzeichnis), einen DN verwendet er direkt (Groß- und Kleinschreibung sowie Leerzeichen um `,` und `=` zählen nicht); dazu die Sperre unter dem eingegebenen Namen und dessen Verzögerung je Konto. Ergebnis der Suche in `data.ldap_directory`: `found`, `not_found`, `unavailable` (mit Warnung, dann `--ldap=<DN>` angeben), `not_configured` oder `skipped` (DN eingegeben). Ein lokales Konto findet `--ldap=<name>` nur über genau diesen Benutzernamen oder diese Adresse (nicht `<name>-xxxx`); ist eines verknüpft, hebt der Befehl dessen DN-Sperre mit auf, nennt es in `data.local_user_id` und im Audit als `target_user_id` und verweist für die übrigen Sperren auf `--user`. Genau eine der Optionen `--user` und `--ldap` ist anzugeben, sonst Exit 2 (`invalid_option` bei beiden, `missing_value` ohne beide; seit 4.3.3 mit Audit-Eintrag). Ohne Eingriff endet die Sperre nach `LDAP_LOCKOUT_WINDOW` ([AUTH-SETTINGS.md](../admin/users-groups/AUTH-SETTINGS.md#anmeldung-mit-firmenkonto-seit-430)). Anmeldeversuche mit Benutzername oder Adresse, die in die Sperre je IP zählen, entfernt der Befehl seit 4.3.2 nur mit `--ip` und nur von dieser Adresse (sonst setzte er auch den Zähler eines Angreifers zurück); eine ungültige Adresse ist ein Benutzungsfehler (Exit 2, `invalid_value`). Verbleiben solche Zeilen, meldet er sie als Warnung und in `data.per_address_attempts_kept`; sie verfallen mit der Sperrdauer. Einträge anderer Konten, auch von derselben IP, bleiben. `data.removed_attempts`, `data.per_address_attempts_kept`. Die Adresse steht weder in der Ausgabe noch im Audit |
| `user:mfa-reset` | Z | `--user`, `--yes`, `--keep-passkeys`, `--end-sessions` (`--revoke-passkeys` veraltet) | Zwei-Faktor-Anmeldung zurücksetzen (Notfallzugang): Secret, Status und Backup-Codes entfernen, Fehlversuche des zweiten Faktors löschen, das Konto per Mail benachrichtigen. Die Passwortsperre bleibt. Seit 4.3.3 entfernt der Befehl standardmäßig auch alle Passkeys des Kontos, denn ohne TOTP meldet ein Passkey allein an (Audit `passkeys_revoked`, `data.passkeys_revoked`, auch ohne TOTP). `--keep-passkeys` behält sie; der Befehl nennt sie dann (`data.passkeys`, Warnung). `--revoke-passkeys` ist seit 4.3.3 ohne Wirkung und bleibt für Skripte erlaubt; zusammen mit `--keep-passkeys`: Exit 2, `invalid_option`. `--end-sessions` beendet alle Sitzungen und API-Tokens (`Auth::revokeAllSessions()`, Initiator `cli`, `data.sessions_ended`; scheitert das: Exit 1, `sessions_end_failed`), auch ohne TOTP. Ohne TOTP, ohne Passkeys und ohne `--end-sessions` ändert der Befehl nichts (`two_factor_reset` = false). Ließ sich die Mail nicht senden, ist das eine Warnung |

`--user` nimmt eine ID, eine E-Mail-Adresse (mit `@`) oder einen Benutzernamen. Eine reine Zahl ohne führende Null
sucht der Befehl seit 4.3.2 als ID und als Benutzername; passt sie auf zwei verschiedene Konten, endet er mit Exit 2
(`ambiguous_user`) ohne Änderung – dann das Konto über die E-Mail-Adresse angeben. Unbekannt: Exit 1
(`user_not_found`). Im Audit steht das Konto als `target_user_id`; eine Adresse in `--user` wird dort redigiert.

**Passwörter nimmt die Konsole nie als Argument an**: Sie stünden sonst in der Prozessliste und im Shell-Verlauf.
`--password-stdin` liest genau eine Zeile von STDIN (höchstens 4096 Bytes; nur der Zeilenumbruch am Ende fällt weg,
Leerzeichen gehören zum Passwort). Im Terminal fragt die Konsole zweimal ohne Echo; weichen die Eingaben ab, endet
sie mit `password_mismatch`. Seit 4.3.2 stellt sie das Terminal auch nach Strg+C wieder her (`input_aborted`) und
liest kein Passwort, wenn sich das Echo nicht abschalten lässt (`echo_unavailable`). Eine leere Eingabe ist `missing_value` (Exit 2). Das Passwort erscheint weder in der
Ausgabe noch im Audit oder in einem Log.

```bash
printf '%s\n' "$NEUES_PASSWORT" | sudo -u www-data php CMS/cli.php user:reset-password --user=redaktion --password-stdin
```

Dienste, die ein Befehl aufruft, schreiben ihre eigenen Audit-Einträge weiter (etwa `system.maintenance.enabled` mit „über die Konsole“). Sie tragen wie der Eintrag `cli.<befehl>` die Quelle `cli`, den OS-Benutzer und den Befehl.

#### Alarme

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `alerts:list` | L | `--open`, `--source=<quelle>`, `--limit=1..500` | Alarme wie auf *Website-Zustand → Alarme*: offene und entwarnte `error`/`critical`, die noch niemand bestätigt hat; offene zuerst, dann nach Schwere (Standard höchstens 100). `--open` nur offene, `--source` nur eine Quelle (`cron`, `backup`, `offsite`, `update`, `schema`, `mail_queue`, `security`, `webhook`, `system`, `payment`, `downloads` oder `plugin:<slug>`). `data.alerts` je Alarm: `alert` (Schlüssel; der JSON-Rahmen redigiert Felder mit „key“ im Namen), `source`, `severity`, `title`, `message`, `first_raised_at`, `last_raised_at`, `occurrences`, `suppressed_count`, `last_sent_at`, `resolved_at`, `acknowledged_at` (UTC); Kontext und bestätigendes Konto gibt der Befehl nicht aus |
| `alerts:test` | S | `--severity=info\|warning\|error\|critical`, `--channel=admin,webhook,mail` | Testalarm `system.test` wie die Schaltfläche der Seite (Standard `warning`, alle Kanäle): neue Phase, sofort entwarnt; Mindestschwere je Kanal und Mail-Budget gelten, bei `error`/`critical` folgt eine Entwarnungsmail. `--channel` beschränkt auf die genannten Kanäle. Meldung und `data.channels` nennen die Kanäle, die zugestellt haben; keiner: Exit 1 (`not_delivered`) |
| `alerts:ack` | S | `<schlüssel>` | bestätigt einen Alarm wie *Bestätigen* auf der Seite (offen, oder entwarnt mit `error`/`critical`); der Admin-Hinweis endet. Ohne Konto (`acknowledged_by` leer), der Audit-Eintrag `cli.alerts:ack` nennt den Betriebssystem-Benutzer. Unbekannt oder schon bestätigt: Exit 1 (`not_found`); ungültiger Schlüssel: Exit 2. Die Zeile bleibt dabei offen; einen Alarm, der geschlossen werden soll, entwarnt `alerts:resolve` |
| `alerts:resolve` | S | `<schlüssel>` oder `--source=plugin:<slug>` | seit 4.3.3: entwarnt einen offenen Alarm von Hand wie *Entwarnen* auf der Seite und bestätigt ihn zugleich (eine bestehende Bestätigung bleibt); `--source` alle offenen Alarme einer Plugin-Quelle, höchstens 500 je Lauf (etwa solche, die bis 4.3.1 beim automatischen Deaktivieren eines Plugins offen blieben). Der Zustand wird nicht geprüft: Besteht er weiter, meldet ihn die Quelle als neuen Alarm. Entwarnungsmail wie bei der automatischen Entwarnung (nur nach einer Zustellung in dieser Phase, ab `error`, mit `alerts.send_resolved`) mit dem Text „Von Hand entwarnt …“. Genau eins von Schlüssel und `--source`, sonst Exit 2 (`invalid_option`); ungültiger Schlüssel oder Quelle außer `plugin:<slug>`: Exit 2 (`invalid_value`); nichts offen: Exit 1 (`not_found`). `data`: `count`, `alerts`, bei `--source` auch `source`. Audit `cli.alerts:resolve` (`resolved`) und je Alarm `alerts.resolved_manually` |
| `alerts:check` | S | – | die [Prüfer](../admin/system-settings/MONITORING.md#prüfer) sofort laufen lassen wie der stündliche Cron (`cron.stale`, `backup.stale`, `mail.queue_stale`, `mail.queue_poisoned`, `disk.low`, `schema.pending`, seit 4.3.3 `ops.lock_overdue:<name>`); gemeldete Zustände gehen wie dort über den `AlertService` und seine Entprellung. Meldung `Gemeldet: <schlüssel>, …` oder `Keine Auffälligkeiten.` Vor dem Datenbank-Update auf v28: Exit 3 (`schema_pending`). Scheitert ein Prüfer: Exit 1 (`check_failed`), die übrigen laufen trotzdem. `data`: `checks` (Ergebnis je Schlüssel: `raised`, `resolved`, `skipped`, `waiting` oder `failed`), `raised` |

Alle Befehle `alerts:*` enden vor dem Datenbank-Update auf Schema v28 (ohne Tabelle `alert_state`) mit Exit 3 (`schema_pending`).

#### Community

| Befehl | Art | Optionen | Wirkung |
|---|---|---|---|
| `community:recount` | S | `--dry-run`, `--forum=<id>` | berechnet die Community-Zähler aus den Daten neu und schreibt nur abweichende Werte: je Thema `reply_count`, `reaction_count`, letzter Beitrag und `has_attachments`, je Beitrag `reaction_count`, je Forum `topic_count`, `post_count` und letzter Beitrag, je Mitglied `topic_count`, `post_count`, `solutions_count`, `reactions_received` und `reactions_given`. Es gilt die S1-Regel wie im laufenden Betrieb ([Community](../admin/community/README.md#datenschutz-und-löschfristen)). Jedes Thema, jedes Forum und je 100 Mitglieder laufen in einer eigenen Transaktion unter den Sperren der Schreibpfade (Forum → Thema → Beitrag → Mitglied); Antworten, Reaktionen und Verschiebungen dürfen während des Laufs weitergehen. Ein schreibender Lauf hält die Sperre `community-recount`; ist sie belegt, Exit 75 (`lock_active`). `--dry-run` liest nur, braucht keine Sperre und meldet die Abweichungen. `--forum` beschränkt den Lauf auf die Themen dieses Forums, das Forum selbst und die Mitglieder, die darin geschrieben oder reagiert haben; ein unbekanntes Forum oder ein Wert, der keine positive Zahl ist, endet mit Exit 2 (`invalid_value`). Ein Thema ohne veröffentlichten Beitrag behält seine Aktivitätszeit. Meldung `Korrigiert: <n> Themen, … (<n> Themen, … geprüft).` oder `… geprüft, alle Zähler stimmten.`; geänderte Zeilen erhalten `version + 1` und `updated_at`. `data`: `dry_run`, `forum`, `checked` und `changed` (je `topics`, `posts`, `forums`, `members`), `examples` (bis zu 20 Zeilen wie `Thema 12: reply_count 5 → 3`). Audit `cli.community:recount` mit `changed_topics`, `changed_posts`, `changed_forums`, `changed_members` und `forum`. Seit 4.3.3 hält ein vollständiger schreibender Lauf (ohne `--dry-run` und ohne `--forum`) seinen Zeitpunkt in `settings` fest (`community_recount.last_run`, UTC) und beendet damit den Hinweis „Community-Zähler neu berechnen“ in `status`, in den Systemhinweisen und unter *Community → Übersicht* |
| `media:repair-paths` | S | `--dry-run` | seit 4.3.6: verschiebt Bilder und Dateien, die Editor.js-Uploads und Theme-Logos bis 4.3.5 bei eingeschaltetem `organize_month_year` in einen Datumsordner `JJJJ/MM/TT` gelegt hatten, während der Inhalt auf den Pfad ohne Datumsordner verweist (404). Grundlage ist der Verwendungsindex `media_usage`; vorher unter *Medien → Medien-Werkzeuge* neu aufbauen. Für jeden verwiesenen, fehlenden Pfad unter `editorjs/`, `articles/`, `pages/`, `hub-sites/`, `events/` und `theme-logos/` wird genau eine gleichnamige Datei in einem Datumsordner direkt darunter gesucht, an den verwiesenen Pfad verschoben (Metadaten und erzeugte Fassungen ziehen mit) und nachbearbeitet: Metadaten-Entfernung ohne Neukodierung, WebP und AVIF nach *Medien → Einstellungen*. Inhalte werden nicht geändert. Mehrere Kandidaten gelten als mehrdeutig und bleiben liegen. Steht die Datei im Datumsordner oder eine ihrer erzeugten Fassungen selbst im Verwendungsindex (etwa ein korrekter Upload ab 4.3.6 mit gleichem Namen wie eine früher gelöschte Datei), bleibt sie ebenfalls liegen und wird unter `referenced` gemeldet; den alten Verweis im Inhalt bitte von Hand prüfen. `--dry-run` ändert nichts. Meldung `<n> Datei(en) verschoben, <n> mehrdeutig, <n> im Datumsordner selbst verwendet (nicht verschoben), <n> ohne Datei, <n> fehlgeschlagen.` bzw. `Trockenlauf: …` oder `Keine fehlenden Editor.js-Pfade im Verwendungsindex.`; schlägt eine Verschiebung fehl, Exit 1 (`repair_failed`). `data`: `checked`, `repaired` (je `path`, `from`), `ambiguous` (je `path`, `candidates`), `referenced` (je `path`, `from`, `referenced`: die verwiesenen Dateien im Datumsordner), `failed` (je `path`, `from`, `message`), `not_found`, `dry_run`. Audit `cli.media:repair-paths` mit `repaired`, `ambiguous`, `referenced` und `dry_run`. Ein erneuter Lauf verschiebt nichts mehr; mehrdeutige, selbst verwendete und fehlende Pfade werden erneut gemeldet ([Medien](../admin/media/MEDIA.md#editorjs-uploads-und-datumsordner)) |
| `media:repair-references` | S | `--dry-run` | seit 4.3.11: prüft alle Bildverweise in Beiträgen, Seiten, englischen Fassungen (`content_en`), Revisionen, Hub-Sites, Formularen, Downloads, Bausteinen, Knowledgebase, SEO- und Theme-Einstellungen. Fehlt die Datei, wird der Verweis auf die vorhandene Fassung umgestellt (`bild.png` → `bild.webp`, `bild-1024x467.png` → `bild.webp`), sonst das Original aus `cache/performance-webp-backups/` zurückgeholt. Was dann noch fehlt, steht mit Fundstelle in der Ausgabe (`missing`). `updated_at` bleibt; der Lauf ist wiederholbar |

Der Befehl braucht das Community-Schema, nicht das eingeschaltete Modul: Zähler lassen sich auch bei abgeschaltetem Forum korrigieren. Er schreibt keine Moderationseinträge; ein Lauf mit Änderungen protokolliert im Log-Kanal `community`.

### Einen Befehl schreiben

Ein Befehl implementiert `CMS\Cli\Command` oder erweitert `CMS\Cli\AbstractCommand`:

```php
final class StatusCommand extends \CMS\Cli\AbstractCommand
{
    public function description(): string
    {
        return 'Zustand der Installation';
    }

    public function execute(\CMS\Cli\Input $input, \CMS\Cli\Output $output): \CMS\Ops\RunResult
    {
        $output->progress('Prüfe …');

        return \CMS\Ops\RunResult::ok('Alles in Ordnung.', ['version' => \CMS\Version::CURRENT]);
    }
}
```

| Methode | Standard | Bedeutung |
|---|---|---|
| `options()` | keine | `['name' => ['value' => true, 'choices' => [...], 'sensitive' => true, 'required' => true, 'description' => '…']]`; `required` prüft die Konsole vor dem Start des CMS |
| `arguments()` | keine | `['name' => ['required' => true, 'description' => '…']]` in Reihenfolge |
| `writes()` | `false` | schreibend: Audit-Eintrag |
| `destructive()` | `false` | zerstörend: zusätzlich Bestätigung, Audit mit `warning` |
| `auditCategory()` | `system` | Kategorie des Audit-Eintrags |
| `preflightProfile()` | `null` | Profil für `Ops\Preflight` (`status`, `general`, `update`, `schema`, `backup`) |
| `auditMetadata(RunResult)` | `[]` | zusätzliche skalare Metadaten für den Audit-Eintrag (nur `AbstractCommand`), z. B. `target_user_id` bei `user:*`, Sicherung und Rollback-Snapshot bei `backup:restore` |

Für lange Läufe gibt es `AbstractCommand::MAX_SECONDS` (Option `--max-seconds`) mit `maxSeconds($input)` und die
Warnung `AbstractCommand::BUDGET_EXHAUSTED`. Geheime Eingaben liest `CMS\Cli\SecretInput::read()`.

Ausgaben: `Output::line()` schreibt nur im Textmodus auf STDOUT, `Output::progress()` auf STDERR (nicht bei `--quiet`). Das Ergebnis gibt der Befehl als `Ops\RunResult` zurück; die Konsole formatiert es und leitet den Exitcode ab. Andere Ausgaben (`echo`, `print`, `var_dump()`, angezeigte Warnungen) fängt die Konsole seit 4.3.3 ab und meldet sie als Warnung (`CMS\Cli\OutputCapture`); sie erreichen STDOUT nicht. Nicht abgefangen werden `fwrite(STDOUT)` und `php://stdout`. Code, der alle Ausgabepuffer schließt (`while (ob_get_level() > 0) ob_end_clean();`), schließt auch den der Konsole; bis zur nächsten Prüfstelle kann Ausgabe dann durchkommen.

Befehlsnamen bestehen aus Kleinbuchstaben, Ziffern und Bindestrich, optional mit einem Namensraum (`cache:clear`). `help` ist reserviert.

### Erweiterung durch Plugins

Plugins melden Befehle über den Filter `cms_cli_commands` an (seit 4.3.0). Der Filter beginnt mit einem leeren
Array; als zweites Argument erhält er die vorhandenen Befehle (nur zum Lesen):

```php
\CMS\Hooks::addFilter('cms_cli_commands', static function (array $commands): array {
    $commands['shop:sync'] = new \MyPlugin\Cli\SyncCommand();

    return $commands;
});
```

Regeln (`CMS\Cli\PluginCommands::validate()`):

- Der Name hat die Form `<namensraum>:<aktion>` (`^[a-z][a-z0-9-]*:[a-z][a-z0-9-]*$`, höchstens 64 Zeichen).
- Core-Namensräume sind reserviert, auch solche ohne Befehle: `alerts`, `backup`, `cache`, `check`, `cli`,
  `community`, `core`, `cron`, `diagnose`, `help`, `maintenance`, `media` (seit 4.3.6), `queue`, `retention`, `schema`, `search`,
  `sitemap`, `status`, `system`, `update`, `user`, `webhooks`. Ein Plugin kann deshalb keinen Core-Befehl ersetzen.
- Der Wert implementiert `CMS\Cli\Command`.
- `preflightProfile()` liefert `null` oder ein bekanntes Profil (`status`, `general`, `update`, `schema`, `backup`). Seit 4.3.2 wird ein Befehl mit unbekanntem Profil oder mit einem `preflightProfile()`, das eine Ausnahme wirft, schon bei der Anmeldung verworfen. Wirft `auditMetadata()`, entsteht der Audit-Eintrag trotzdem, mit `audit_metadata_failed` (Klasse der Ausnahme).
- Verworfene Anmeldungen meldet die Konsole als `Hinweis: …` auf STDERR (nicht bei `--quiet`; STDOUT bleibt bei
  `--json` ein Objekt) und im Log-Kanal `cli`. Wirft der Filter eine Ausnahme, laufen die Core-Befehle weiter; der
  Hinweis nennt nur die Klasse der Ausnahme.

Wann die Konsole Plugins abfragt:

| Aufruf | CMS geladen | Filter abgefragt |
|---|---|---|
| Core-Befehl (`status`, `cache:clear` …) | vor dem Ausführen | nein |
| möglicher Plugin-Befehl (`shop:sync`) | ja, nach der root-Sperre | ja, einmal |
| Tippfehler in einem Core-Namensraum (`cache:clearr`) | nein | nein, Exit 2 `unknown_command` |
| `help plugins`, `help shop:sync` | ja | ja |
| `help`, `--version` | nein | nein; die Übersicht verweist auf `help plugins` |
| mit `--no-plugins` | wie oben, ohne Plugins | nein; `shop:sync` endet mit Exit 4 `plugins_disabled` |

Für Plugin-Befehle gilt derselbe Rahmen wie für Core-Befehle: Pflichtargumente und -optionen, Bestätigung bei
`destructive()`, Vorprüfung über `preflightProfile()`, genau ein Audit-Eintrag `cli.<befehl>` mit der Kategorie aus
`auditCategory()`, redigierte Ausgabe und Exitcodes. Lässt sich ein Plugin selbst nicht laden (Fehler beim Start
des CMS), bleibt `--no-plugins` der Weg zu den Core-Befehlen. Ein vollständiges Beispiel steht in
[../plugins/PLUGIN-DEVELOPMENT.md](../plugins/PLUGIN-DEVELOPMENT.md#konsolenbefehle-seit-430).

### Verwandte Dokumente

[CORE-CLASSES.md](CORE-CLASSES.md#konsole-seit-430) · [../plugins/PLUGIN-DEVELOPMENT.md](../plugins/PLUGIN-DEVELOPMENT.md) · [ARCHITECTURE.md](ARCHITECTURE.md) · [SECURITY.md](SECURITY.md) · [../INSTALLATION.md](../INSTALLATION.md) · [../admin/system-settings/MONITORING.md](../admin/system-settings/MONITORING.md)
