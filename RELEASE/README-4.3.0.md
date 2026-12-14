# 365CMS – Projektdokumentation | Abschnitt: Release-Pakete 4.3.0

## English

This release directory documents the distributable `4.3.0` packages (release date 2026-12-14, database schema `v28`). Both packages contain deployable code only; installation-specific runtime data is never part of a package.

4.3.0 is about operations:

- **Console:** `CMS/cli.php` runs status checks (`status`, `check`, `diagnose`), the database update (`schema:status`, `schema:update --backup`), backups (`backup:create`, `backup:list`, `backup:verify`, `backup:restore`), cache, cron, mail queue, search index, sitemap, webhooks, retention rules, community counters and emergency access to accounts (`user:create`, `user:reset-password`, `user:unlock`, `user:mfa-reset`). Fixed exit codes, `--json` for exactly one JSON object, `--yes` for destructive commands, an audit entry per writing command. It refuses to run as root unless `--allow-root` is given. Plugins can register their own commands (`cms_cli_commands`).
- **Locks:** cron, mail queue, backups, database update, retention rules and core update share named locks under `cache/locks/` (or `CMS_LOCK_PATH`). A lock is released when its process ends; stale lock files are gone.
- **Alerts:** failed cron runs and cron tasks, failed backups and offsite copies, failed updates and database updates, a disabled webhook endpoint, a stale cron, an old backup, a stale or poisoned mail queue, low disk space, a pending database update and the security thresholds raise an alert. Delivery by admin notice, mail (up to five addresses, critical and errors direct, warnings via the mail queue) and the webhook event `alert.raised`, with cooldowns, a mail budget and a resolution mail. New page *Monitoring → Alerts* with the capability `manage_alerts`; plugins register alert types with `cms_alert_types`.
- **Carried over from 4.2:** WordPress import in time-limited steps, payment fixes (end of month, refunds of earlier periods, `livemode`, payment after cancellation), line wrapping in invoice PDFs, webhook targets checked on save, LDAP sign-in at `/cms-login`, `community:recount`.

**Update notes:**

1. Turn on maintenance mode (*Settings → General*, `/admin/settings`; from 4.3 on also `php cli.php maintenance:on`).
2. Replace the files with the update package or let *Admin → Updates* install it.
3. As the web server user, in the installation's `CMS/` folder: `php cli.php schema:update --backup`, then `php cli.php check`. *Admin → Updates* runs the same database update.
4. Turn maintenance mode off.

The first request after the swap already moves the schema to `v28`; `schema:update` completes the version state and writes the audit entry. For 24 hours after the database update the alert checks only report as admin notices, so an updated site does not send mail about older conditions. Own nginx configurations must block `cli.php` like `config.php`; `.htaccess` and the nginx example do this. Existing cron lines with `cron.php` keep working.

The package is not signed; the SHA-256 checksum is verified.

Contents: `365CMS-4.3.0-update.zip`, `365CMS-4.3.0-full.zip`, `365CMS-4.3.0-update.json`, `365CMS-4.3.0-SHA256SUMS.txt`.

## Deutsch

Dieses Verzeichnis dokumentiert die auslieferbaren Pakete `4.3.0` (Release 14.12.2026, Datenbankschema `v28`). Update- und Vollpaket enthalten ausschließlich auslieferbaren Code; installationsspezifische Laufzeitdaten gehören nie in ein Paket.

Schwerpunkt von 4.3.0 ist der Betrieb:

- **Konsole:** `CMS/cli.php` übernimmt Statusprüfungen (`status`, `check`, `diagnose`), das Datenbank-Update (`schema:status`, `schema:update --backup`), Sicherungen (`backup:create`, `backup:list`, `backup:verify`, `backup:restore`), Cache, Cron, Mail-Warteschlange, Suchindex, Sitemap, Webhooks, Löschfristen, Community-Zähler und den Notfallzugang zu Konten (`user:create`, `user:reset-password`, `user:unlock`, `user:mfa-reset`). Feste Exitcodes, mit `--json` genau ein JSON-Objekt, `--yes` für zerstörende Befehle, ein Audit-Eintrag je schreibendem Befehl. Als root startet sie nur mit `--allow-root`. Plugins melden eigene Befehle an (`cms_cli_commands`).
- **Sperren:** Cron, Mail-Warteschlange, Sicherungen, Datenbank-Update, Löschfristen und Core-Update nutzen gemeinsame, benannte Sperren unter `cache/locks/` (oder `CMS_LOCK_PATH`). Eine Sperre endet mit ihrem Prozess; liegen gebliebene Sperrdateien gibt es nicht mehr.
- **Alarme:** Gescheiterte Cron-Läufe und Cron-Aufgaben, gescheiterte Sicherungen und Offsite-Kopien, gescheiterte Updates und Datenbank-Updates, ein abgeschalteter Webhook-Empfänger, ein stehender Cron, eine zu alte Sicherung, eine hängende oder aufgegebene Mail-Warteschlange, wenig freier Speicher, ein ausstehendes Datenbank-Update und die Sicherheitsschwellen lösen einen Alarm aus. Zustellung als Admin-Hinweis, per Mail (bis zu fünf Adressen, kritisch und Fehler direkt, Warnungen über die Mail-Warteschlange) und als Webhook-Ereignis `alert.raised`, mit Cooldowns, Mail-Budget und Entwarnung. Neue Seite *Monitoring → Alarme* mit dem Recht `manage_alerts`; Plugins melden Alarmtypen über `cms_alert_types` an.
- **Übernommen aus 4.2:** WordPress-Import in zeitbegrenzten Schritten, Korrekturen bei Zahlungen (Monatsende, Erstattung früherer Perioden, `livemode`, Zahlung nach Storno), Zeilenumbruch in Rechnungs-PDFs, Prüfung von Webhook-Zielen beim Speichern, LDAP-Anmeldung an `/cms-login`, `community:recount`.

**Hinweise zum Update:**

1. Wartungsmodus einschalten (*Einstellungen → Allgemein*, `/admin/settings`; ab 4.3 auch `php cli.php maintenance:on`).
2. Dateien mit dem Update-Paket tauschen oder über *Admin → Updates* installieren.
3. Als Benutzer des Webservers im Ordner `CMS/` der Installation: `php cli.php schema:update --backup`, danach `php cli.php check`. *Admin → Updates* führt dasselbe Datenbank-Update aus.
4. Wartungsmodus ausschalten.

Schon der erste Aufruf nach dem Tausch hebt das Schema auf `v28` an; `schema:update` schließt den Versionsstand ab und schreibt den Audit-Eintrag. In den ersten 24 Stunden nach dem Datenbank-Update melden die Alarm-Prüfer nur als Admin-Hinweis, damit ein frisch aktualisiertes System nicht wegen älterer Zustände Mails verschickt. Eigene nginx-Konfigurationen müssen `cli.php` wie `config.php` sperren; `.htaccess` und das nginx-Beispiel tun das. Bestehende Cron-Zeilen mit `cron.php` laufen weiter.

Das Paket ist nicht signiert; geprüft wird die SHA-256-Prüfsumme.

Inhalt: `365CMS-4.3.0-update.zip`, `365CMS-4.3.0-full.zip`, `365CMS-4.3.0-update.json`, `365CMS-4.3.0-SHA256SUMS.txt`.
