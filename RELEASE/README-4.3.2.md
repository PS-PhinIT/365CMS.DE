# 365CMS – Projektdokumentation | Abschnitt: Release-Pakete 4.3.2

## English

This release directory documents the distributable `4.3.2` packages. The release date is 2026-12-22 and the database schema stays `v28`. Both packages contain deployable code only. Installation-specific runtime data is never part of a package.

4.3.2 fixes the low findings and notes of the audit of 4.3.0.

- **Alerts:**
  - Titles and messages are shortened after redaction, so repeats and escalations are no longer lost under a strict `sql_mode`.
  - The immediate webhook delivery runs after the alert, so `webhook.endpoint_disabled` arrives.
  - A quarter of the hourly mail budget is reserved for `critical` alerts.
  - `alert_state` accepts no new plugin keys beyond 1,000 rows.
  - Plugins that the CMS deactivates on load resolve their alerts.
  - The form “E-mail and thresholds” requires `manage_alerts`.
- **Console and backups:**
  - `user:unlock` lifts per-IP counters only with `--ip=<address>`.
  - `user:mfa-reset` reports passkeys and has `--revoke-passkeys` and `--end-sessions`.
  - A numeric `--user` that matches two accounts is refused (`ambiguous_user`).
  - `status` reports a pending version state and a downgrade.
  - `diagnose --output` refuses targets inside the CMS directory.
  - Backups with symlinked parts count as incomplete.
  - The rollback snapshot of a restore is not copied offsite.
  - Lock errors end with the right exit codes (75 or 1).
  - If the preflight is blocked by a running core update, a command ends with `update_in_progress` and exit 75 instead of exit 3, even when other rows also block.
- **Locks and operations:**
  - Symlinks, hard links and non-files are refused as lock files. New lock files get mode 0660, and existing lock files with 0664 are set to 0660 by their owner on the next acquire.
  - `check` reports the lock directory, permissions, overdue locks, network file systems and owners.
  - Free lock files are removed after 30 days.
  - Control characters are stripped from console text output, and credentials are masked with the same patterns everywhere.
  - `update.php` honours the update lock.
  - A wrong PHP binary ends `cli.php` with exit 1.
  - The OPcache reset records its result.
  - Interactive password entry restores the terminal after Ctrl+C (`input_aborted`). If echo cannot be turned off (no `stty`, `proc_open` disabled, Windows), it ends with `echo_unavailable` (exit 2) before reading; then pass the password to `--password-stdin` from a file or pipe.
  - The GitHub update check recognises tags with an upper-case `V`. `update:check` ends with `update_version_invalid` (exit 1) if the source reports an update with a version that is not `x.y.z`.
  - Without `posix`, the console reads the user ID from `/proc` on Linux.
- **LDAP sign-in:**
  - A directory account is locked in the CMS after 3 failures for 30 minutes, so the CMS login cannot lock it in Active Directory.
  - Unknown names cost the same directory operations as known ones.
  - A taken local user name no longer causes HTTP 500.
- **Other:**
  - The importer (cms-importer 3.2.1) creates no duplicates when an aborted import is resumed.
  - `fec0::/10` is treated as private.
  - The service period on invoices is correct across a DST change.
  - The unused elFinder connector is removed.
  - Line breaks in comments are kept when a comment is submitted. Comments saved before 4.3.2 cannot be restored.

**Update notes:**

1. Turn on maintenance mode (*Settings → General* or `php cli.php maintenance:on`).
2. Replace the files with the update package or let *Admin → Updates* install it.
3. As the web server user, in the installation's `CMS/` folder:
   - Run `php cli.php schema:update`. The schema stays `v28`, but the stored version must move to 4.3.2. Until then `php cli.php status --exit-on=error` reports an error.
   - Then run `php cli.php check`.
4. Turn maintenance mode off.

Behaviour changes to check:

- **LDAP lock:** the per-account lock is on by default. Set `LDAP_LOCKOUT_THRESHOLD` (0 = off, at most 10) and `LDAP_LOCKOUT_WINDOW` (60 to 7200 seconds) in `config/app.php` if your directory policy needs other values. The threshold should stay below the lockout threshold of the directory.
- **Lock file permissions:** lock files are now 0660 (new ones at once, existing 0664 files on their owner's next acquire). Console and PHP-FPM must therefore share a group, and other users can no longer read them.
- **`CMS_LOCK_PATH`:** a custom path must be used by 365CMS only, because retention removes free `*.lock` files there after 30 days.
- **Hosts without `posix`:** on Unix hosts where the user ID also cannot be read from `/proc/self/status` (Linux only), every command except `--version` and `help` ends with `root_unknown` (exit 4) unless `--allow-root` is set. Windows is not affected.
- **Alert mails:** with the default budget of 20 mails per hour, at most 15 non-critical alert mails go out per hour.

The package is not signed. The SHA-256 checksum is verified.

Contents: `365CMS-4.3.2-update.zip`, `365CMS-4.3.2-full.zip`, `365CMS-4.3.2-update.json`, `365CMS-4.3.2-SHA256SUMS.txt`.

## Deutsch

Dieses Verzeichnis dokumentiert die auslieferbaren Pakete `4.3.2`. Release ist der 22.12.2026, das Datenbankschema bleibt `v28`. Update- und Vollpaket enthalten ausschließlich auslieferbaren Code. Installationsspezifische Laufzeitdaten gehören nie in ein Paket.

4.3.2 behebt die Befunde „niedrig“ und die Hinweise aus dem Audit von 4.3.0.

- **Alarme:**
  - Titel und Text werden nach der Redaktion gekürzt. Wiederholungen und Eskalationen gehen so unter striktem `sql_mode` nicht mehr verloren.
  - Die sofortige Webhook-Zustellung läuft nach dem Alarm, sodass `webhook.endpoint_disabled` ankommt.
  - Ein Viertel des Mail-Budgets je Stunde bleibt `critical`-Alarmen vorbehalten.
  - `alert_state` nimmt ab 1 000 Zeilen keine neuen Plugin-Schlüssel mehr an.
  - Plugins, die das CMS beim Laden deaktiviert, entwarnen ihre Alarme.
  - Das Formular „E-Mail und Schwellen“ verlangt `manage_alerts`.
- **Konsole und Sicherungen:**
  - `user:unlock` hebt Zähler je IP nur noch mit `--ip=<adresse>` auf.
  - `user:mfa-reset` meldet Passkeys und kennt `--revoke-passkeys` und `--end-sessions`.
  - Ein numerisches `--user`, das auf zwei Konten passt, wird abgelehnt (`ambiguous_user`).
  - `status` meldet einen offenen Versionsstand und ein Downgrade.
  - `diagnose --output` lehnt Ziele im CMS-Verzeichnis ab.
  - Sicherungen mit Teilen als Symlink gelten als unvollständig.
  - Der Rollback-Snapshot einer Wiederherstellung wird nicht offsite kopiert.
  - Sperrfehler enden mit den richtigen Exitcodes (75 bzw. 1).
  - Sperrt die Vorprüfung wegen eines laufenden Core-Updates, endet ein Befehl mit `update_in_progress` und Exit 75 statt 3, auch wenn weitere Zeilen sperren.
- **Sperren und Betrieb:**
  - Symlinks, harte Links und Nicht-Dateien werden als Sperrdatei abgelehnt. Neue Sperrdateien bekommen 0660, vorhandene mit 0664 setzt ihr Besitzer beim nächsten Sperren auf 0660.
  - `check` meldet Sperrverzeichnis, Rechte, überfällige Sperren, Netzwerk-Dateisysteme und Besitzer.
  - Freie Sperrdateien werden nach 30 Tagen entfernt.
  - Die Konsole entfernt Steuerzeichen aus der Textausgabe, Zugangsdaten werden überall mit denselben Mustern maskiert.
  - `update.php` beachtet die Update-Sperre.
  - Ein falsches PHP-Binary beendet `cli.php` mit Exit 1.
  - Der OPcache-Reset hält sein Ergebnis fest.
  - Die Passworteingabe im Terminal stellt nach Strg+C den Terminalzustand wieder her (`input_aborted`). Lässt sich das Echo nicht abschalten (kein `stty`, `proc_open` gesperrt, Windows), endet sie vor dem Lesen mit `echo_unavailable` (Exit 2); dann das Passwort per Umleitung an `--password-stdin` übergeben.
  - Die Update-Prüfung über GitHub erkennt Tags mit großem `V`. `update:check` endet mit `update_version_invalid` (Exit 1), wenn die Quelle ein Update mit einer Version meldet, die nicht `x.y.z` ist.
  - Ohne `posix` liest die Konsole die Benutzerkennung unter Linux aus `/proc`.
- **LDAP-Anmeldung:**
  - Ein Verzeichniskonto wird nach 3 Fehlversuchen für 30 Minuten im CMS gesperrt. So kann der CMS-Login es nicht im Active Directory sperren.
  - Unbekannte Namen kosten dieselben Verzeichnisanfragen wie bekannte.
  - Ein lokal vergebener Benutzername führt nicht mehr zu HTTP 500.
- **Sonstiges:**
  - Der Importer (cms-importer 3.2.1) legt beim Fortsetzen eines abgebrochenen Imports keine Dubletten an.
  - `fec0::/10` gilt als privat.
  - Der Leistungszeitraum auf Rechnungen stimmt über eine Zeitumstellung hinweg.
  - Der ungenutzte elFinder-Connector entfällt.
  - Zeilenumbrüche in Kommentaren bleiben beim Absenden erhalten. Vor 4.3.2 gespeicherte Kommentare lassen sich nicht wiederherstellen.

**Hinweise zum Update:**

1. Wartungsmodus einschalten (*Einstellungen → Allgemein* oder `php cli.php maintenance:on`).
2. Dateien mit dem Update-Paket tauschen oder über *Admin → Updates* installieren.
3. Als Benutzer des Webservers im Ordner `CMS/` der Installation:
   - `php cli.php schema:update` ausführen. Das Schema bleibt `v28`, aber der gespeicherte Versionsstand muss auf 4.3.2 wechseln. Bis dahin meldet `php cli.php status --exit-on=error` einen Fehler.
   - Danach `php cli.php check` ausführen.
4. Wartungsmodus ausschalten.

Diese Änderungen im Verhalten prüfen:

- **LDAP-Sperre:** Die Sperre je Verzeichniskonto ist ohne weiteres Zutun aktiv. Andere Werte setzen `LDAP_LOCKOUT_THRESHOLD` (0 = aus, höchstens 10) und `LDAP_LOCKOUT_WINDOW` (60 bis 7200 Sekunden) in `config/app.php`. Die Schwelle sollte unter der Sperrschwelle des Verzeichnisses liegen.
- **Rechte der Sperrdateien:** Sperrdateien haben jetzt 0660 (neue sofort, vorhandene mit 0664 beim nächsten Sperren durch ihren Besitzer). Konsole und PHP-FPM brauchen deshalb eine gemeinsame Gruppe, andere Benutzer können sie nicht mehr lesen.
- **`CMS_LOCK_PATH`:** Ein eigener Pfad darf nur 365CMS nutzen, denn die Aufbewahrung löscht dort freie `*.lock`-Dateien nach 30 Tagen.
- **Hosts ohne `posix`:** Auf Unix-Hosts, auf denen sich die Benutzerkennung auch nicht aus `/proc/self/status` lesen lässt (nur Linux), endet jeder Befehl außer `--version` und `help` ohne `--allow-root` mit `root_unknown` (Exit 4). Windows ist nicht betroffen.
- **Alarm-Mails:** Beim Standard-Budget von 20 Mails je Stunde gehen höchstens 15 nicht kritische Alarm-Mails je Stunde hinaus.

Das Paket ist nicht signiert. Geprüft wird die SHA-256-Prüfsumme.

Inhalt: `365CMS-4.3.2-update.zip`, `365CMS-4.3.2-full.zip`, `365CMS-4.3.2-update.json`, `365CMS-4.3.2-SHA256SUMS.txt`.
