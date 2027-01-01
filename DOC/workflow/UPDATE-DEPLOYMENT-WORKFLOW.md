# 365CMS Projektdokumentation | Workflow: Update und Deployment
> **Stand:** 2027-01-01 | **Version:** 4.5.2 | **Status:** Stable | **Statusquelle:** [STATUS.md](../../DOC_PLAN/STATUS.md)
> **Quellen:** `CMS/admin/updates.php`, `CMS/admin/modules/system/UpdatesModule.php`, `CMS/core/Services/UpdateService.php`, `CMS/core/Services/BackupService.php`, `CMS/core/Services/OpcacheWarmupService.php`, `CMS/core/SchemaManager.php`, `CMS/install.php`, `CMS/install/`, `CMS/update.json`

## English (summary)

Recommended order for every release: **backup → check → core → database → plugins/theme → verify**. The admin page `/admin/updates` reads the core source (`core_update_url`, default `https://365cms.de/marketplace/core/365cms/update.json`, GitHub fallback), plugin registry and theme marketplace (results cached one hour). Installation is refused without a valid SHA-256 checksum; since 4.2.21 the release packages are unsigned, so host, checksum and version are what the updater verifies. Archives are extracted with limits (5,000 entries, 256 MB per file, 512 MB total). Core swaps preserve `backups/`, `cache/`, `config/`, `config.php`, `logs/`, `marketplace/`, `private/`, `uploads/` and, since 4.0.0, plugins and themes that are not part of the package (only the bundled `cms-importer` and `cms-default` are replaced; an update from 3.x still runs the old updater, which replaces `plugins/` and `themes/` completely, so back up extra plugins and themes first). Since 4.5.1 updates keep all own files: entries in the CMS directory stay, own files inside core folders are moved to `backups/update-dateien/`. This applies to updates started from 4.5.1 on; older versions still run their own updater, so back up own files first (table in section A). Keep a separate copy of `config/app.php`; it holds `CMS_ENCRYPTION_KEY`, without which encrypted settings, TOTP secrets and encrypted backups cannot be read. Afterwards run the database update to the current schema `v31` (since 4.5.0; on large sites on the console with `php cli.php schema:update --backup`). For manual deployments (Git/SFTP) the same rules apply: never overwrite `config/`, `private/` and `uploads/`, then open `/admin/updates` and run the database update. During the file swap, `index.php`, `cron.php` and `orders.php` answer with 503 + `Retry-After` while `CMS/cache/.update.lock` exists.

## Deutsch

### Voraussetzungen

- PHP **8.4.1+** (`CMS_MIN_PHP_VERSION`), Erweiterungen `pdo`, `pdo_mysql`, `mbstring`, `json`, `curl`, `gd`, `zip`.
- Schreibrechte auf `config/`, `private/` (bzw. `CMS_PRIVATE_PATH`), `uploads/`, `cache/`, `logs/`, das Backup-Verzeichnis (`backups/` bzw. seit 4.0.0 `CMS_BACKUP_PATH`), `assets/` und, für Core-Updates, den CMS-Ordner.
- Mindestens 1 GB freier Speicher (Warnung unter 2 GB).
- Aktuelles Backup **inklusive** separat gesicherter `CMS/config/app.php` (nicht Bestandteil des CMS-Backups). Sie enthält seit 4.0.0 auch `CMS_ENCRYPTION_KEY`: Ohne diesen Schlüssel sind verschlüsselte Einstellungen, TOTP-Secrets und verschlüsselte Backups nicht mehr lesbar.

### A) Update über das Admin-Panel

1. **Backup:** `/admin/backups` → „Vollständiges Backup“ (`create_full`), anschließend `validate`.
2. **Prüfen:** `/admin/updates` → `check_updates` (erzwingt eine neue Abfrage statt des 1-Stunden-Caches). Release-Notizen (`RELEASE/README-<Version>.md`) und [Changelog](../../Changelog.md) lesen; `critical: true` beachten.
3. **Core installieren** (`install_core`): Preflight → Download (nur erlaubte Hosts) → SHA-256-Prüfung → seit 4.2.9 Versionsprüfung (nur neuere Versionen) und Signaturprüfung, sobald ein Vertrauensanker hinterlegt ist ([core/SECURITY.md](../core/SECURITY.md) §8a; die Pakete sind seit 4.2.21 unsigniert, es gilt die SHA-256-Prüfung) → Entpacken in Staging → Austausch. Geschützt bleiben `backups/`, `cache/`, `config/`, `config.php`, `logs/`, `marketplace/`, `private/`, `uploads/`. Marketplace-Hosts sichern `marketplace/` vor dem Update von 4.0.0, weil dort noch der alte Updater läuft. In `plugins/` und `themes/` werden ab 4.0.0 nur die mitgelieferten Ordner (`cms-importer`, `cms-default`) ersetzt, nachinstallierte Plugins und eigene Themes bleiben. Beim Update von 3.x auf 4.0.0 läuft noch der alte Updater, der beide Ordner vollständig ersetzt: zusätzliche Plugins und Themes vorher sichern.
4. **Datenbank aktualisieren** (`run_database_update`): `DatabaseUpdateRunner` führt die Migrationen erneut aus und schreibt `installed_cms_version`, `installed_cms_schema_version`, `db_schema_version`. Ein Downgrade (Datenbank neuer als Code) wird nicht automatisch durchgeführt. Seit 4.3.3 wartet der Schritt nicht auf eine laufende Wiederherstellung, sondern meldet „Eine Wiederherstellung läuft bereits seit …“; danach erneut ausführen. Die automatische Migration beim ersten Aufruf nach dem Austausch läuft unter derselben Sperre `schema`. Auch ohne Schemaänderung (4.2.21 bis 4.2.24) `/admin/updates` einmal öffnen: Die Schema-Prüfung legt fehlende Indizes an. 4.3.0 hebt das Schema auf `v28` an (Tabelle `alert_state`, Recht `manage_alerts`); 4.3.1 bis 4.3.3 ändern das Schema nicht.
5. **Plugins/Theme** (`install_plugin`, `install_theme`) in dieser Reihenfolge aktualisieren.
6. **Nacharbeiten:** Cache leeren (`/admin/performance-cache`), Sicherheits-Audit (`/admin/security-audit`), Systemprüfung (`/admin/info`, `/admin/diagnose`), Stichprobe im Frontend. Der Bootstrap erkennt geänderte Dateien und wärmt den OPcache vor (`OpcacheWarmupService::maybeWarmAfterDeploy()`).

**Eigene Dateien:** Am sichersten liegen sie in `uploads/`, in einem eigenen Ordner direkt im CMS-Verzeichnis oder daneben im FTP-Root. Dort lässt sie jedes Update ab 4.5.1 stehen. Was Du in Ordnern des CMS ablegst (`assets/`, `core/`, mitgelieferte Themes), verschiebt das Update nach `backups/update-dateien/`; Anpassungen am Aussehen gehören in ein eigenes Theme.

Den Austausch führt immer der Updater der **installierten** Version aus. Der Schutz gilt deshalb erst für Updates, die Du aus 4.5.1 heraus startest. Vor dem Update aus einer älteren Version sichern und danach zurückkopieren:

| Installierte Version | Was das Update noch löscht |
|---|---|
| bis 4.3.5 | alles Eigene direkt im CMS-Verzeichnis, auch `DOC/` |
| 4.3.6 bis 4.3.10, 4.3.11 (erste Ausgabe) | `DOC/` im CMS-Verzeichnis und alles aus der nächsten Zeile |
| 4.3.11 (zweite Ausgabe) bis 4.5.0 | `data/`, `vendor/`, `README.md`, `CHANGELOG.md`, `default.php`, `media-proxy.php`, `update.json` im CMS-Verzeichnis |
| alle bis 4.5.0 | eigene und geänderte Dateien in Ordnern des CMS und in mitgelieferten Plugins und Themes |

`uploads/` und Ordner neben dem CMS-Verzeichnis löscht keine dieser Versionen. Nur „Dokumentation von GitHub laden“ ersetzte bis 4.5.0 einen vorhandenen `DOC/` vollständig, auch neben dem CMS-Verzeichnis. Einzelheiten, Ablage und Aufbewahrung: [admin/system-settings/UPDATES.md](../admin/system-settings/UPDATES.md#eigene-dateien).

**Update-Sperre:** Während des Dateitauschs setzt der Updater `CMS/cache/.update.lock` (Inhalt: Ablaufzeit, 5 Minuten) und entfernt sie danach in jedem Fall; anschließend leert er OPcache und Stat-Cache. Solange die Datei existiert, antworten `index.php` (Frontend, `/admin`, `/member`, `/api`), `cron.php` und `orders.php` noch vor dem Bootstrap mit **503** und `Retry-After` (API und Cron als JSON `{"success":false,"error":"maintenance"}`, CLI-Cron mit Exit-Code 75). Eine Sperre gilt höchstens 60 Minuten ab Änderungszeit; hängen gebliebene Sperren laufen dadurch von selbst ab.

### B) Manuelles Deployment (Git, SFTP, CI)

1. Wartungsfenster ankündigen; Backup wie oben. Das Paket vorher prüfen: im Checkout unter `RELEASE/PUBLIC/` mit `sha256sum -c --ignore-missing SHA256SUMS`, ein einzeln geladenes Paket gegen `sha256` (Update-Paket) bzw. `full_package_sha256` (Vollpaket) aus `core/365cms/update.json` (die Pakete sind seit 4.2.21 unsigniert). Sobald Pakete wieder signiert werden, zusätzlich mit dem Werkzeug aus dem Repository `php RELEASE/tools/sign-update.php verify --package=365CMS-<v>-full.zip` (prüft die `.sig` gegen die Anker im Code des Checkouts, [core/SECURITY.md](../core/SECURITY.md) §8a).
2. **Update-Sperre setzen:** leere Datei `CMS/cache/.update.lock` anlegen (per FTP neu erstellen, nicht mit altem Zeitstempel hochladen; per Shell `touch CMS/cache/.update.lock`). Sie gilt 60 Minuten; längere Übertragungen zwischendurch erneut anlegen. Das erste Einspielen einer Version mit Sperrprüfung ist noch ungeschützt, weil die alte `index.php` die Datei nicht kennt.
3. Neue Dateien nach `CMS/` übertragen, **ohne** `config/`, `config.php`, `uploads/`, `private/`, `cache/`, `logs/`, `backups/` und (auf Marketplace-Hosts) `marketplace/` zu überschreiben. Bei Git-basierten Deployments diese Pfade außerhalb der Arbeitskopie halten oder ignorieren.
4. Datei-Rechte prüfen (Webserver-Benutzer muss `uploads/`, `cache/`, `logs/` und das Backup-Verzeichnis, `backups/` bzw. `CMS_BACKUP_PATH`, schreiben können).
5. OPcache leeren (PHP-FPM-Reload) oder auf die automatische Erkennung im Bootstrap vertrauen.
6. **Update-Sperre entfernen:** `CMS/cache/.update.lock` löschen.
7. Als Administrator `/admin/updates` öffnen → `run_database_update`. Seit 4.3.0 geht das auch auf der Konsole, als Benutzer des Webservers: `sudo -u www-data php CMS/cli.php schema:update --backup`, danach `php CMS/cli.php check` ([core/CLI.md](../core/CLI.md)). Den Wartungsmodus schalten dort `maintenance:on` und `maintenance:off`.
8. Nacharbeiten wie in A) Schritt 6.

Beispiel (rsync):

```bash
ssh user@server 'touch /var/www/365cms/cache/.update.lock'
rsync -av --delete \
  --exclude 'config/' --exclude 'config.php' \
  --exclude 'uploads/' --exclude 'private/' --exclude 'cache/' --exclude 'logs/' --exclude 'backups/' \
  --exclude 'marketplace/' \
  ./CMS/ user@server:/var/www/365cms/
ssh user@server 'rm -f /var/www/365cms/cache/.update.lock'
```

> **Achtung `config/app.php`:** `CMS/index.php` lädt `config/app.php` vor `config.php`. Wird `config/app.php` durch ein Deployment ersetzt oder vom Installer neu erzeugt, gehen eigene Konstanten verloren. Eigene Werte daher dokumentieren und nach jedem Installer-Lauf prüfen (siehe [core/STATUS.md](../core/STATUS.md)). Das gilt besonders für `CMS_ENCRYPTION_KEY`, `CMS_ENCRYPTION_KEYS_PREVIOUS` und `CMS_BACKUP_PATH`.

### C) Neuinstallation

`/install.php` führt durch PHP-/Erweiterungsprüfung, Datenbankzugang, Admin-Konto und schreibt `config/app.php` (siehe [INSTALLATION.md](../INSTALLATION.md)). Ist bereits eine Konfiguration vorhanden, legt der Installer eine Lock-Datei an und blockiert weitere Aufrufe mit HTTP 403.

### D) Rückfall (Rollback)

1. Dateien aus dem Backup bzw. der Vorversion zurückspielen (ohne `config/`, `private/`, `uploads/`). Im Repository liegt nur das Vollpaket des aktuellen Release (`RELEASE/PUBLIC/core/365cms/365CMS-<Version>-full.zip`); das der Vorversion steht in der Git-Historie (bis 4.3.3 unter `RELEASE/365CMS-<Version>-full.zip`, z. B. `git show 47c15ed05^:RELEASE/365CMS-4.3.3-full.zip > 365CMS-4.3.3-full.zip`).
2. Datenbank aus dem `database_*.sql[.gz]`-Dump über `/admin/backups` → `restore` wiederherstellen (vorher `validate`).
3. Cache leeren, Anmeldung und Kernseiten prüfen.

### E) Cron nach dem Update

Prüfen, ob der Cron-Aufruf weiterläuft (`php CMS/cron.php --task=all` bzw. die konfigurierte Variante). Unterstützte Tasks: `all`, `mail-queue`, `hourly`, `daily`, `feeds` sowie generische `cms_cron_*`-Hooks. Details: [admin/system-settings/SYSTEM.md](../admin/system-settings/SYSTEM.md).

### F) Release im Marketplace veröffentlichen (Betreiber von 365cms.de)

Die Pakete unter `RELEASE/` baut seit 4.3.0 `php RELEASE/tools/build-release.php` aus einem Commit (Standard `HEAD`, mit `git archive`, also nur versionierte Dateien). Vorher prüft das Werkzeug, dass `Version::CURRENT`, `CMS/update.json`, der Changelog-Abschnitt mit Datum, die Schema-Version in `SchemaManager`, `MigrationManager` und Manifest, `RELEASE/README-<v>.md` und die Sperre von `cli.php` in `.htaccess` zusammenpassen. Es schreibt Update- und Vollpaket, das Manifest `365CMS-<v>-update.json` und `365CMS-<v>-SHA256SUMS.txt` und trägt die Prüfsumme in `CMS/update.json` ein. Zeitstempel und Reihenfolge der Einträge sind fest, deshalb ergibt derselbe Commit dieselben Pakete; `--check=<v> [--ref=<commit>]` vergleicht vorhandene Pakete mit einem Commit. Seit 4.3.4 werden diese Dateien unter `RELEASE/` nicht mehr committet (`.gitignore`); veröffentlicht und committet werden die Kopien in `RELEASE/PUBLIC/core/365cms/`, die `build-public.php` anlegt, dazu `RELEASE/README-<v>.md` und `CMS/update.json`. Ohne die Dateien unter `RELEASE/` prüft `--check` die Pakete in `RELEASE/PUBLIC/core/365cms/`. Seit 4.3.6 prüft der Bau außerdem, dass `CMS/core/core-root-entries.json` (Liste der Core-Einträge im CMS-Root, nach der der Updater fremde Dateien stehen lässt) genau die oberste Ebene des Update-Pakets nennt, und `--check` vergleicht die SHA-256 des Update-Pakets immer mit `checksum_sha256` aller vorhandenen Manifeste der Version (`RELEASE/365CMS-<v>-update.json`, Manifest im Vollpaket, `RELEASE/PUBLIC/core/365cms/update.json` und `manifest.json`, `CMS/update.json`); bis 4.3.5 entfiel dieser Vergleich, sobald das Manifest unter `RELEASE/` vorlag.

`RELEASE/PUBLIC/` enthält den Inhalt von `https://365cms.de/marketplace/`: Core-Update (`core/365cms/update.json`, Update- und Vollpaket), die öffentlichen Plugins und Themes mit `index.json`, `manifest.json` und `update.json` je Paket sowie `SHA256SUMS`. Gebaut wird der Ordner mit `php RELEASE/tools/build-public.php --seed=<cms-marketplace/seed>` aus dem Seed-Katalog des Plugins cms-marketplace und den Paketen in `RELEASE/`; ändert sich nur der Core, übernimmt `--keep-catalog` (seit 4.3.0) Plugins und Themes aus dem vorhandenen Ordner. Seit 4.3.6 prüft `build-public.php` zuerst alle Eingaben (Pakete des Seed-Katalogs, Core-Manifest, Prüfsumme des Update-Pakets, Vollpaket) und baut in einem Arbeitsordner neben dem Ziel, der erst am Ende getauscht wird; bei einem Fehler bleibt `RELEASE/PUBLIC/` unverändert (bis 4.3.5 löschte es den Ordner vorher, ein fehlendes Vollpaket fiel nicht auf). Ohne Vollpaket baut es nur mit `--no-full`; `--release-dir=<ordner>` liest die Pakete aus einem anderen Ordner als `RELEASE/`. Hochladen, Seed-Import und Kontrolle beschreibt `RELEASE/PUBLIC/README.md`.

### Checkliste

- [ ] Backup erstellt und validiert, `config/app.php` separat gesichert
- [ ] Release-Notizen gelesen, PHP-Version passt
- [ ] Bei Updates aus 4.5.0 und älter: eigene Dateien laut Abschnitt A gesichert
- [ ] Core aktualisiert, Datenbank-Update ausgeführt, Schema = `v34`
- [ ] Plugins/Theme aktualisiert
- [ ] Cache geleert, Audit ohne kritische Befunde
- [ ] Login, Admin, Member-Bereich, Kontaktformular, Mailversand getestet

## Verwandte Dokumente

- [admin/system-settings/UPDATES.md](../admin/system-settings/UPDATES.md) · [admin/system-settings/BACKUP.md](../admin/system-settings/BACKUP.md) · [admin/plugins/UPDATES.md](../admin/plugins/UPDATES.md)
- [INSTALLATION.md](../INSTALLATION.md) · [core/DATABASE-SCHEMA.md](../core/DATABASE-SCHEMA.md)
