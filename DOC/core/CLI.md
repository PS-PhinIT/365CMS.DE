# 365CMS Projektdokumentation | Core: Konsole (`cli.php`)

> **Stand:** 2026-12-14 | **Version:** 4.3.0 (in Entwicklung) | **Status:** Rahmen umgesetzt, Befehle folgen

## English (summary)

`CMS/cli.php` is the command-line entry point of 365CMS (since 4.3.0). It runs only under the PHP CLI SAPI: a web request gets an empty 404 before any configuration is loaded, and `.htaccess` plus the nginx example block the file as well. Every command returns a run result with a stable exit code (0 ok, 1 error, 2 usage, 3 blocked, 4 denied, 75 busy). `--json` prints exactly one JSON object on STDOUT. The console refuses to run as root unless `--allow-root` is given, asks before destructive commands (or accepts `--yes`), and writes one audit entry `cli.<command>` for every writing or destructive command. While a core update is running, it ends with exit code 75 before loading the core. The framework is in place; the commands are added step by step during 4.3.0 and are listed by `php cli.php help`.

## Deutsch

### Aufruf

```bash
php CMS/cli.php <befehl> [argumente] [--option=wert] [--json] [--quiet] [--yes] [--no-plugins] [--allow-root]
```

```bash
php CMS/cli.php help [befehl]
```

- Die Konsole läuft nur unter der PHP-CLI. Ein Aufruf über den Webserver erhält 404 ohne Inhalt, noch bevor die Konfiguration geladen wird. Zusätzlich sperren `.htaccess` und das nginx-Beispiel in [../INSTALLATION.md](../INSTALLATION.md) die Datei (403).
- Das Arbeitsverzeichnis ist beliebig; Pfade gelten relativ zur Installation.
- Die Konsole lädt `config.php` wie `cron.php`. Fehlt `config/app.php`, endet sie mit einer Meldung auf STDERR und Exit 1, statt zum Installer umzuleiten.
- `help` und `--version` laden das CMS nicht. Sie funktionieren deshalb auch ohne Datenbank.

### Globale Optionen

| Option | Wirkung |
|---|---|
| `--json` | genau ein JSON-Objekt auf STDOUT; Fortschritt und Hinweise nur auf STDERR |
| `--quiet` | keine Ausgabe bei Erfolg; Fehler weiter auf STDERR |
| `--yes` | bestätigt zerstörende Befehle ohne Rückfrage |
| `--no-plugins` | lädt keine Plugins (Konstante `CMS_CLI_NO_PLUGINS`) |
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
| 4 | `denied` | Lauf als root ohne `--allow-root` |
| 75 | `busy` | Sperre belegt oder Core-Update läuft; später erneut versuchen (wie `cron.php`) |

### Fehlercodes des Rahmens

| Code | Status | Auslöser |
|---|---|---|
| `unknown_command` | `usage` | Befehl nicht vorhanden |
| `invalid_option` | `usage` | unbekannte Option oder Option eines Befehls vor dem Befehl |
| `invalid_value` | `usage` | Wert an einer Option ohne Wert oder außerhalb der erlaubten Auswahl |
| `missing_value` | `usage` | Option ohne den nötigen Wert |
| `missing_argument`, `unexpected_argument` | `usage` | Pflichtargument fehlt bzw. zu viele Argumente |
| `confirmation_required` | `usage` | zerstörender Befehl ohne Terminal und ohne `--yes` |
| `confirmation_declined` | `usage` | Rückfrage im Terminal verneint |
| `root_denied` | `denied` | Lauf als root ohne `--allow-root` |
| `update_in_progress` | `busy` | Core-Update läuft (`cache/.update.lock`) |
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

Im Textmodus stehen Meldung und Daten auf STDOUT (`schlüssel: wert`), Warnungen als „Warnung: …“ und Fehler als „Fehler (code): …“ auf STDERR.

### Ablauf eines Befehls

1. `cli.php` prüft die SAPI und die Update-Sperre `cache/.update.lock` (gleiche Regel wie `cron.php`: höchstens eine Stunde gültig). Erst danach lädt es Konfiguration und Autoloader.
2. Die Kommandozeile wird zerlegt; `--version` und die Hilfe werden ohne CMS beantwortet.
3. Läuft der Prozess als root und fehlt `--allow-root`, endet der Lauf mit Exit 4. Grund: Dateien, die der Befehl anlegt, gehörten sonst root und wären für PHP-FPM nicht beschreibbar. Die Hilfe ist auch als root erlaubt.
4. Pflichtargumente werden geprüft.
5. Zerstörende Befehle fragen im Terminal nach (bestätigt mit „ja“, „j“, „yes“ oder „y“). Ohne Terminal und ohne `--yes` endet der Lauf mit `confirmation_required`.
6. Das CMS startet (`Bootstrap`). Mit `--no-plugins` lädt der `PluginManager` keine Plugins.
7. Für die Dauer des Befehls ist der `OpsContext` `cli` aktiv. Audit-Einträge, die der Befehl selbst schreibt, erhalten so `source`, `os_user` und `command`.
8. Verlangt der Befehl eine Vorprüfung, läuft `Ops\Preflight` mit dessen Profil. Blockiert sie, endet der Lauf mit Exit 3, ohne dass der Befehl ausgeführt wird.
9. Wirft der Befehl eine Ausnahme, gibt die Konsole nur den Klassennamen aus. Die redigierte Meldung steht im Log-Kanal `cli` (`logs/cli-JJJJ-MM-TT.log`). Dort landen auch alle anderen Fehlschläge.

### Audit

Jeder schreibende oder zerstörende Befehl, der gestartet wurde, schreibt genau einen Eintrag über `AuditLogger`, auch wenn er fehlschlägt oder die Vorprüfung ihn blockiert. Benutzungsfehler, die root-Sperre und ein gescheiterter Start des CMS erzeugen keinen Eintrag:

| Feld | Wert |
|---|---|
| Kategorie | vom Befehl festgelegt (Standard `system`) |
| Aktion | `cli.<befehl>`, z. B. `cli.cache:clear` |
| Schweregrad | `info`; `warning` bei zerstörenden Befehlen und bei Fehlschlägen |
| Benutzer | leer (kein Web-Konto) |
| Metadaten | `source` (`cli`), `os_user`, `command`, `options`, `arguments`, `status`, `code`, `exit_code`, `duration_ms` |

Werte sensibler Optionen stehen als `[entfernt]` im Eintrag, alle übrigen Werte laufen durch `Ops\Redactor`. Lesende Befehle schreiben keinen Audit-Eintrag.

### Befehle

Der Rahmen ist umgesetzt; die Befehle kommen im Lauf von 4.3.0 hinzu. `php CMS/cli.php help` listet die vorhandenen, `php CMS/cli.php help <befehl>` zeigt Argumente, Optionen und die Art (lesend, schreibend, zerstörend).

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
| `options()` | keine | `['name' => ['value' => true, 'choices' => [...], 'sensitive' => true, 'description' => '…']]` |
| `arguments()` | keine | `['name' => ['required' => true, 'description' => '…']]` in Reihenfolge |
| `writes()` | `false` | schreibend: Audit-Eintrag |
| `destructive()` | `false` | zerstörend: zusätzlich Bestätigung, Audit mit `warning` |
| `auditCategory()` | `system` | Kategorie des Audit-Eintrags |
| `preflightProfile()` | `null` | Profil für `Ops\Preflight` (`status`, `general`, `update`, `schema`, `backup`) |

Ausgaben: `Output::line()` schreibt nur im Textmodus auf STDOUT, `Output::progress()` auf STDERR (nicht bei `--quiet`). Das Ergebnis gibt der Befehl als `Ops\RunResult` zurück; die Konsole formatiert es und leitet den Exitcode ab.

Befehlsnamen bestehen aus Kleinbuchstaben, Ziffern und Bindestrich, optional mit einem Namensraum (`cache:clear`). `help` ist reserviert.

### Verwandte Dokumente

[CORE-CLASSES.md](CORE-CLASSES.md#konsole-seit-430) · [ARCHITECTURE.md](ARCHITECTURE.md) · [SECURITY.md](SECURITY.md) · [../INSTALLATION.md](../INSTALLATION.md) · [../admin/system-settings/MONITORING.md](../admin/system-settings/MONITORING.md)
