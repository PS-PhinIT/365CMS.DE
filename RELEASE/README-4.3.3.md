# 365CMS – Projektdokumentation | Abschnitt: Release-Pakete 4.3.3

## English

This release directory documents the distributable `4.3.3` packages. The release date is 2026-12-27 and the database schema stays `v28`. Both packages contain deployable code only. Installation-specific runtime data is never part of a package.

4.3.3 implements the remaining points of the audit of 4.3.0, including those that were planned for 4.4.

- **Alerts:**
  - Open alerts can be resolved by hand: button “Entwarnen” on *Monitoring → Alarme* (`manage_alerts`) and `php cli.php alerts:resolve <key>` or `--source=plugin:<slug>`. This also closes plugin alerts that stayed open up to 4.3.1.
  - New alert `ops.lock_overdue:<name>` (warning) when a run holds a lock much longer than planned (option *Sperre überfällig ab*, default 200 %, 0 = off). Locks are never broken.
  - `schema.pending` also reports a stored version behind the code, an incomplete schema and a downgrade.
- **Console:**
  - `user:mfa-reset` removes all passkeys by default; `--keep-passkeys` keeps them.
  - `user:unlock --ldap=<name|DN>` lifts the lock of a first company-account sign-in that has no local account yet.
  - Output that plugins write around the console's output (`echo`, displayed warnings) no longer reaches STDOUT. With `--json` it is reported in `data.captured_output`, in text mode as a warning on STDERR.
- **Locks, restore and database update:**
  - A world-writable lock directory is refused (`lock_dir_insecure`). If PHP owns it and it has no sticky bit, 365CMS removes the write bit for others itself.
  - Retention removes only recognisable 365CMS lock files.
  - Restore and database update exclude each other (lock `schema`). The automatic migration after an update and the repair actions under *System → Diagnose (Datenbank)* also run under this lock.
  - `php CMS/update.php` on the command line refuses to run as root and checks the `schema` preflight.
  - The work directories of a file restore are hidden, mode 0700 and protected by `.htaccess` from the start. Leftovers are cleaned up or reported, and a rollback directory with live data is never deleted.
- **LDAP:**
  - Accounts are matched by the directory ID (`objectGUID`, `entryUUID`), so a renamed or moved entry keeps its account, and a reused DN is not given to the former person's account, once that account has stored its ID (next sign-in or *LDAP-Erstsynchronisierung*; run the sync after the update). Accounts without a stored ID are still matched by DN as in 4.3.2. Constant `LDAP_UID_ATTRIBUTE`.
- **Other:**
  - The importer (cms-importer 3.2.2) stores each item with its tags, SEO data and mapping in one transaction.
  - Refunds and renewal orders go by the payment time (`paid_at`), not the order ID.
  - After an update from a version before 4.3.0, `status`, the admin and the community overview suggest running `community:recount`.

**Update notes:**

1. Before the update, run `php cli.php check` as the web server user. If the row `locks` shows „für alle beschreibbar“ (in 4.3.2 code `lock_permissions`, from 4.3.3 on `lock_dir_insecure`), run `chmod o-w` on the lock directory (0775, with setgid 2775).
2. Turn on maintenance mode (*Settings → General* or `php cli.php maintenance:on`).
3. Replace the files with the update package or let *Admin → Updates* install it.
4. As the web server user, in the installation's `CMS/` folder:
   - Run `php cli.php schema:update`. The schema stays `v28`, but the stored version must move to 4.3.3. From 4.3.3 on, the alert `schema.pending` sends a warning if this step is missing for more than one hour after a core update.
   - Then run `php cli.php check`.
5. Turn maintenance mode off.

Behaviour changes to check:

- **nginx:** add `location ~ ^/\.?365cms_restore_ { return 403; }` to the block with the private paths (see `DOC/INSTALLATION.md`). Apache is covered by the shipped `.htaccess`.
- **Lock directory:** a world-writable directory (also 1777 like `/tmp`) stops cron, mail queue, backup, restore, database update, installing core, plugin and theme updates, the table repair under *System → Diagnose (Datenbank)*, retention, import and `community:recount`. Fix the permissions. Stopgap: `define('CMS_LOCK_ALLOW_WORLD_WRITABLE', true);` in `config/app.php`.
- **`update.php` as root:** `php CMS/update.php` ends with exit 4 when run as root. Use `sudo -u www-data php CMS/update.php` or add `--allow-root` on purpose. A run also checks the `schema` preflight like `cli.php schema:update`: if it blocks (e.g. disk space, unwritable paths), `update.php` ends with exit 3 and changes nothing; notes go to STDERR, the JSON on STDOUT keeps its keys.
- **`user:mfa-reset`:** scripts that should reset TOTP only need `--keep-passkeys`. Installations before 4.3.3 do not know this option and end with exit 2.
- **Cron with `>/dev/null`:** for console calls such as `php cli.php cron:run >/dev/null`, captured plugin output now appears as a warning on STDERR and cron mails it (`cron.php` is unchanged). Use `--quiet` for silent runs. `define('CMS_CLI_STRAY_OUTPUT', 'passthrough');` restores the old behaviour in text and quiet mode.
- **Automatic migration:** it is skipped while a database update or a restore holds the `schema` lock and runs on a later request. `define('CMS_SCHEMA_BOOTSTRAP_LOCK', false);` restores the old behaviour.
- **LDAP directory ID:** existing accounts store the ID on their next sign-in or synchronisation. `define('LDAP_UID_ATTRIBUTE', 'none');` turns the matching off. To bind a local account on purpose to a new directory entry under the same DN (for example after restoring the directory with new IDs), delete its stored ID: `DELETE FROM cms_user_meta WHERE meta_key = 'ldap_guid' AND user_id = <ID>;` (adjust the table prefix). A reused DN with a different e-mail address gets a new account; with the same address the sign-in is refused. Matching by e-mail address remains for accounts without an LDAP link, so users should not be allowed to change their own `mail` attribute in the directory.
- **Community counters:** if the Community module is on and holds posts from a version before 4.3.0, `php cli.php status --exit-on=warning` ends with exit 1 until a complete `community:recount` has run (a complete run under 4.3.0 to 4.3.2 counts if its audit entry still exists) or the hint is dismissed. `define('CMS_COMMUNITY_RECOUNT_HINT', false);` turns the hint off.
- **Restore as the web server user:** start `backup:restore` as the web server user, not as root. A rollback directory the web server cannot read is always reported and never deleted.

The package is not signed. The SHA-256 checksum is verified.

Contents: `365CMS-4.3.3-update.zip`, `365CMS-4.3.3-full.zip`, `365CMS-4.3.3-update.json`, `365CMS-4.3.3-SHA256SUMS.txt`.

## Deutsch

Dieses Verzeichnis dokumentiert die auslieferbaren Pakete `4.3.3`. Release ist der 27.12.2026, das Datenbankschema bleibt `v28`. Update- und Vollpaket enthalten ausschließlich auslieferbaren Code. Installationsspezifische Laufzeitdaten gehören nie in ein Paket.

4.3.3 setzt die restlichen Punkte aus dem Audit von 4.3.0 um, auch die bisher für 4.4 vorgemerkten.

- **Alarme:**
  - Offene Alarme lassen sich von Hand entwarnen: Schaltfläche „Entwarnen“ auf *Monitoring → Alarme* (`manage_alerts`) und `php cli.php alerts:resolve <schlüssel>` bzw. `--source=plugin:<slug>`. Damit schließen sich auch Plugin-Alarme, die bis 4.3.1 offen geblieben sind.
  - Neuer Alarm `ops.lock_overdue:<name>` (warning), wenn ein Lauf eine Sperre deutlich länger hält als vorgesehen (Einstellung *Sperre überfällig ab*, Standard 200 %, 0 = aus). Sperren werden nie gebrochen.
  - `schema.pending` meldet auch eine gespeicherte Version hinter dem Code, ein unvollständiges Schema und ein Downgrade.
- **Konsole:**
  - `user:mfa-reset` entfernt standardmäßig alle Passkeys; `--keep-passkeys` behält sie.
  - `user:unlock --ldap=<name|DN>` hebt die Sperre einer ersten Anmeldung mit Firmenkonto auf, zu der es noch kein lokales Konto gibt.
  - Ausgaben, die Plugins am Ausgaberahmen vorbei erzeugen (`echo`, angezeigte Warnungen), gelangen nicht mehr auf STDOUT. Mit `--json` stehen sie in `data.captured_output`, im Textmodus als Warnung auf STDERR.
- **Sperren, Wiederherstellung und Datenbank-Update:**
  - Ein für alle beschreibbares Sperrverzeichnis wird abgelehnt (`lock_dir_insecure`). Gehört es PHP und hat es kein Sticky-Bit, entzieht 365CMS das Schreibrecht für alle selbst.
  - Die Aufbewahrung löscht nur erkennbare Sperrdateien von 365CMS.
  - Wiederherstellung und Datenbank-Update schließen sich aus (Sperre `schema`). Auch die automatische Migration nach einem Update und die Reparatur-Aktionen unter *System → Diagnose (Datenbank)* laufen unter dieser Sperre.
  - `php CMS/update.php` auf der Konsole startet nicht als root und prüft die Vorprüfung `schema`.
  - Die Arbeitsverzeichnisse einer Datei-Wiederherstellung sind versteckt, haben 0700 und sind ab dem Anlegen per `.htaccess` geschützt. Reste werden aufgeräumt oder gemeldet, ein Rückfall-Verzeichnis mit Live-Daten wird nie gelöscht.
- **LDAP:**
  - Konten werden über die Verzeichniskennung (`objectGUID`, `entryUUID`) zugeordnet. Ein umbenannter oder verschobener Eintrag behält sein Konto, ein wiederverwendeter DN geht nicht an das Konto der früheren Person, sobald dieses Konto seine Kennung gespeichert hat (nächste Anmeldung oder *LDAP-Erstsynchronisierung*, nach dem Update ausführen). Konten ohne gespeicherte Kennung werden wie in 4.3.2 über den DN zugeordnet. Konstante `LDAP_UID_ATTRIBUTE`.
- **Sonstiges:**
  - Der Importer (cms-importer 3.2.2) speichert jeden Eintrag mit Schlagwörtern, SEO-Daten und Zuordnung in einer Transaktion.
  - Erstattungen und Folgebestellungen richten sich nach der Zahlungszeit (`paid_at`), nicht nach der Bestell-ID.
  - Nach einem Update von einer Version vor 4.3.0 empfehlen `status`, der Admin und die Community-Übersicht `community:recount`.

**Hinweise zum Update:**

1. Vor dem Update als Benutzer des Webservers `php cli.php check` ausführen. Zeigt die Zeile `locks` „für alle beschreibbar“ (in 4.3.2 Code `lock_permissions`, ab 4.3.3 `lock_dir_insecure`), das Sperrverzeichnis mit `chmod o-w` korrigieren (0775, mit setgid 2775).
2. Wartungsmodus einschalten (*Einstellungen → Allgemein* oder `php cli.php maintenance:on`).
3. Dateien mit dem Update-Paket tauschen oder über *Admin → Updates* installieren.
4. Als Benutzer des Webservers im Ordner `CMS/` der Installation:
   - `php cli.php schema:update` ausführen. Das Schema bleibt `v28`, aber der gespeicherte Versionsstand muss auf 4.3.3 wechseln. Seit 4.3.3 schickt der Alarm `schema.pending` eine Warnung, wenn dieser Schritt nach einem Core-Update länger als eine Stunde fehlt.
   - Danach `php cli.php check` ausführen.
5. Wartungsmodus ausschalten.

Diese Änderungen im Verhalten prüfen:

- **nginx:** In den Block mit den privaten Pfaden `location ~ ^/\.?365cms_restore_ { return 403; }` eintragen (siehe `DOC/INSTALLATION.md`). Unter Apache übernimmt das die mitgelieferte `.htaccess`.
- **Sperrverzeichnis:** Ein für alle beschreibbares Verzeichnis (auch 1777 wie `/tmp`) hält Cron, Mail-Warteschlange, Sicherung, Wiederherstellung, Datenbank-Update, die Installation von Core-, Plugin- und Theme-Updates, die Tabellenreparatur unter *System → Diagnose (Datenbank)*, Aufbewahrung, Import und `community:recount` an. Rechte korrigieren. Übergangsweise: `define('CMS_LOCK_ALLOW_WORLD_WRITABLE', true);` in `config/app.php`.
- **`update.php` als root:** `php CMS/update.php` endet als root mit Exit 4. `sudo -u www-data php CMS/update.php` verwenden oder bewusst `--allow-root` anhängen. Ein Lauf prüft außerdem die Vorprüfung `schema` wie `cli.php schema:update`: Sperrt sie (etwa Speicherplatz, nicht beschreibbare Pfade), endet `update.php` mit Exit 3 und ändert nichts; Hinweise stehen auf STDERR, das JSON auf STDOUT behält seine Schlüssel.
- **`user:mfa-reset`:** Skripte, die nur TOTP zurücksetzen sollen, brauchen `--keep-passkeys`. Installationen vor 4.3.3 kennen die Option nicht und enden damit mit Exit 2.
- **Cron mit `>/dev/null`:** Bei Konsolenaufrufen wie `php cli.php cron:run >/dev/null` erscheinen abgefangene Plugin-Ausgaben jetzt als Warnung auf STDERR, Cron verschickt sie per Mail (`cron.php` ist nicht betroffen). Für stille Läufe `--quiet` verwenden. `define('CMS_CLI_STRAY_OUTPUT', 'passthrough');` stellt das alte Verhalten im Text- und Quiet-Modus her.
- **Automatische Migration:** Sie wird übersprungen, solange ein Datenbank-Update oder eine Wiederherstellung die Sperre `schema` hält, und läuft bei einem späteren Aufruf. `define('CMS_SCHEMA_BOOTSTRAP_LOCK', false);` stellt das alte Verhalten her.
- **LDAP-Verzeichniskennung:** Bestehende Konten speichern die Kennung bei der nächsten Anmeldung oder Synchronisierung. `define('LDAP_UID_ATTRIBUTE', 'none');` schaltet die Zuordnung ab. Soll ein lokales Konto bewusst an einen neuen Verzeichniseintrag unter demselben DN gebunden werden (etwa nach einer Wiederherstellung des Verzeichnisses mit neuen Kennungen), dessen gespeicherte Kennung löschen: `DELETE FROM cms_user_meta WHERE meta_key = 'ldap_guid' AND user_id = <ID>;` (Tabellenpräfix anpassen). Ein wiederverwendeter DN mit anderer Mail-Adresse erhält ein neues Konto; mit derselben Adresse wird die Anmeldung abgewiesen. Der Abgleich über die Mail-Adresse bleibt für Konten ohne LDAP-Verknüpfung bestehen; Benutzer sollten ihr eigenes Attribut `mail` im Verzeichnis daher nicht ändern dürfen.
- **Community-Zähler:** Ist das Community-Modul eingeschaltet und enthält es Beiträge aus einer Version vor 4.3.0, endet `php cli.php status --exit-on=warning` mit Exit 1, bis ein vollständiger `community:recount` gelaufen (ein vollständiger Lauf unter 4.3.0 bis 4.3.2 zählt, solange sein Audit-Eintrag besteht) oder der Hinweis ausgeblendet ist. `define('CMS_COMMUNITY_RECOUNT_HINT', false);` schaltet den Hinweis ab.
- **Wiederherstellung als Webserver-Benutzer:** `backup:restore` als Benutzer des Webservers starten, nicht als root. Ein Rückfall-Verzeichnis, das der Webserver nicht lesen kann, wird immer gemeldet und nie gelöscht.

Das Paket ist nicht signiert. Geprüft wird die SHA-256-Prüfsumme.

Inhalt: `365CMS-4.3.3-update.zip`, `365CMS-4.3.3-full.zip`, `365CMS-4.3.3-update.json`, `365CMS-4.3.3-SHA256SUMS.txt`.
