# 365CMS Projektdokumentation | Admin: Updates

> **Stand:** 2026-12-27 | **Version:** 4.3.5 | **Status:** Stable
> **Route:** `/admin/updates` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_updates`

## English (summary)

`/admin/updates` (`CMS/admin/updates.php` → `CMS/admin/modules/system/UpdatesModule.php` → `CMS\Services\UpdateService`, view `CMS/admin/views/system/updates.php`) checks and installs updates for the core, plugins and the active theme, and runs pending database migrations (`DatabaseUpdateRunner`). Packages must come from allow-listed hosts and carry a SHA-256 checksum; core updates preserve `backups/`, `cache/`, `config/`, `config.php`, `logs/` and `uploads/`; in `plugins/` and `themes/` only the bundled folders (`cms-importer`, `cms-default`) are replaced, so plugins and themes installed later stay in place (since 4.0.0, an update from 3.x still runs the old updater, which replaces both folders completely). Actions: `check_updates`, `run_database_update`, `install_core`, `install_plugin`, `install_theme`. Since 4.0.0, a core manifest with `"critical": true` is shown as a red "critical update" alert. Since 4.2.9 the core manifest may carry Ed25519 signatures (`signatures`); they are checked against trust anchors shipped in the code before the archive is opened and enforced once an anchor exists (`CMS_UPDATE_SIGNATURE_MODE`, see [../../core/SECURITY.md](../../core/SECURITY.md) §8a). No anchor is shipped yet, and the release packages are unsigned since 4.2.21 (decision of 13.12.2026); the updater checks host, SHA-256 and version, and the pre-flight check shows the notice "no trust anchor".

Since 4.3.4 a core update writes the swap journal `cache/.update-swap.json` before the first rename and deletes it after success or a complete rollback. If the process dies in the middle of the swap (OOM kill, reboot, PHP-FPM restart), the journal stays: `index.php`, `cron.php`, `orders.php`, `cli.php` and `update.php` then answer 503 "Update unterbrochen – Wiederherstellung erforderlich" (console: exit code 75) with no time limit, so a half-swapped core never boots or migrates. Recover on the console without the core: `sudo -u www-data php CMS/update-recover.php` (status), then `--rollback` (old version, recommended) or `--forward` (new version, then `schema:update`). Plugin and theme updates keep the old folder inside the rollback container (`365cms_upd_backup_<hex>/<slug>`); leftovers of aborted updates are no longer listed as plugins or themes, and the next update run restores a missing plugin or theme from them. Escape hatch: delete `cache/.update-swap.json` by hand (behaviour up to 4.3.3, not recommended).

Since 4.3.6 a core update only removes or replaces top-level entries that belong to the core: the entries listed in `core/core-root-entries.json` of the installed version and of the package (plus a built-in list of files shipped earlier) and the entries of the package itself. Anything else in the CMS directory (`.well-known/`, `.user.ini`, `robots.txt`, `favicon.ico`, verification files, `sitemap.xml`, own folders) stays; up to 4.3.5 it was deleted. If the installed `.htaccess` differs from the one in the package (own `RewriteBase`, redirects, PHP values), the new one is installed and the old one kept as `.htaccess.bak-<version>` in the CMS directory; the pre-flight check (`htaccess_backup`, code `htaccess_customized`) and the warning centre report it until the backup is deleted. Staging and rollback directories (`365cms_upd_stage_*`, `365cms_upd_backup_*`) carry a `Require all denied` `.htaccess` from the moment they are created. A core update keeps the old top-level entries one level deeper, in `365cms_upd_backup_<hex>/root/`, so the old `.htaccess` stays unchanged there while the container itself is blocked; the packages go to `365cms_upd_stage_<hex>/package/`. The name rule in `CMS/.htaccess` only covers `plugins/` and `themes/` (a per-directory `.htaccess` does not apply to a sibling of the CMS directory); the nginx example blocks the names everywhere. The update check accepts only versions `x.y.z` from the marketplace feed and the GitHub tag; anything else is logged and reported as "no update available" (`update:check`: code `update_version_invalid`).

## Deutsch

### Übersicht

| Bereich | Inhalt |
|---|---|
| Core | installierte Version (`CMS\Version::CURRENT`, derzeit `4.3.5`), verfügbare Version laut Update-Quelle, Release-Notizen, kritisch ja/nein (bei `"critical": true` roter Hinweis „Kritisches Update verfügbar“) |
| Datenbank | installierte und Ziel-Schema-Version (`SchemaManager::SCHEMA_VERSION`, seit 4.3.0 `v28`), Downgrade-Erkennung |
| Plugins | installierte vs. verfügbare Versionen aus der Plugin-Registry |
| Theme | aktives Theme vs. Marktplatz-Version |
| Systemvoraussetzungen | PHP-Version, MySQL/MariaDB-Version, Erweiterungen (`pdo`, `pdo_mysql`, `mbstring`, `json`, `curl`, `gd`, `zip`, seit 4.2.9 empfohlen `sodium`), Schreibrechte (`uploads`, `cache`, `logs`, Backup-Verzeichnis `backups` bzw. seit 4.0.0 `CMS_BACKUP_PATH`, `assets`), freier Speicherplatz |
| Vorabprüfung | seit 4.3.0 die gemeinsame Vorprüfung `CMS\Ops\Preflight` (Profil `update`): Systemvoraussetzungen wie oben, Update-Sperre (`cache/.update.lock`), Wartungsmodus (nur Hinweis, solange er aus ist), Signaturprüfung, seit 4.3.6 gesicherte `.htaccess` (`htaccess_backup`, siehe Austausch). Je Paket: Zielverzeichnis, Paketanforderungen (PHP, 365CMS); beim Core zusätzlich Paketsignatur und letzte Sicherung (Hinweis, wenn keine existiert oder sie älter als 24 Stunden ist; sperrt nicht) |
| Historie | letzte Update-Vorgänge |

### Update-Quellen

| Typ | Einstellung | Standard |
|---|---|---|
| Core | `core_update_url` | `https://365cms.de/marketplace/core/365cms/update.json` |
| Plugins (Index) | `plugin_registry_url` | `https://365cms.de/marketplace/plugins/index.json` |
| Plugins (Basis) | `plugin_marketplace_base_url` | `https://365cms.de/marketplace/plugins` |
| Themes (Index) | `theme_registry_url` | `https://365cms.de/marketplace/themes/index.json` |
| Themes (Basis) | `theme_marketplace_url` | `https://365cms.de/marketplace/themes` |
| Marketplace-Übersicht | `marketplace_public_url` | `https://365cms.de/marketplace-public` |
| Public Einreichung | `marketplace_submit_url` | `https://365cms.de/marketplace-submit` |
| Fallback | GitHub-Repository | `PS-PhinIT/365CMS.DE` über `api.github.com` |

Alle Endpunkte und ihre Defaults sind zentral in `CMS\Services\MarketplaceEndpoints` hinterlegt. Index-Feeds werden geladen, relative Manifest-, Paket- und Asset-Pfade werden gegen die jeweilige Basis-URL aufgelöst. Wird nur Basis oder nur Index angepasst, leitet das System das Gegenstück ab.

Erlaubte Hosts: `365cms.de`, `www.365cms.de`, `365network.de`, `www.365network.de`, `github.com`, `api.github.com`, `codeload.github.com`, `objects.githubusercontent.com`, `raw.githubusercontent.com`. Die Core-Prüfung wird eine Stunde zwischengespeichert, Plugin- und Theme-Prüfungen sechs Stunden, fehlgeschlagene Abrufe 15 Minuten; `check_updates` erzwingt eine neue Prüfung.

**Format `update.json` (Core):**

```json
{
  "slug": "365cms-core",
  "type": "core",
  "version": "4.3.5",
  "min_php": "8.4.1",
  "released": "2026-12-27",
  "schema_version": "v28",
  "download_url": "https://365cms.de/marketplace/core/365cms/365CMS-4.3.5-update.zip",
  "changelog_url": "https://raw.githubusercontent.com/PS-PhinIT/365CMS.DE/main/Changelog.md",
  "checksum_sha256": "<64 Hex-Zeichen>",
  "notes": "…",
  "critical": false,
  "signatures": [
    { "scheme": "365cms-update-signature-v1", "key_id": "<Schlüsselkennung>", "signature": "<Base64, 64 Byte>" }
  ]
}
```

`checksum_sha256` (alternativ `sha256`) ist für die automatische Installation Pflicht; ohne gültige Prüfsumme bietet die Seite nur die manuelle Installation an. `critical` kennzeichnet Sicherheitsupdates (`true`, `1`, `"yes"` oder `"ja"`; fehlend, Listen und andere Werte gelten als „nein“). `signatures` (seit 4.2.9, optional, höchstens vier Einträge, auch als einzelnes Objekt `signature`) enthält Ed25519-Signaturen über Paketname, Pakettyp `update`, Version und SHA-256; erzeugt werden sie beim Release-Schnitt mit `RELEASE/tools/sign-update.php`, das zusätzlich `<paket>.zip.sig` schreibt (siehe [core/SECURITY.md](../../core/SECURITY.md) §8a). Updater vor 4.2.9 ignorieren das Feld.

**Aktueller Stand:** Seit 4.2.21 werden die Pakete `365CMS-<Version>-update.zip` und `-full.zip` (seit 4.3.4 unter `RELEASE/PUBLIC/core/365cms/`) unsigniert ausgeliefert (Entscheidung vom 13.12.2026); das ausgelieferte `CMS/update.json` enthält kein Feld `signatures`, und `UpdateTrustAnchors::ANCHORS` ist leer. Der Updater prüft erlaubten Host, SHA-256-Prüfsumme und Versionsstand; für die manuelle Prüfung stehen die Prüfsummen in `RELEASE/PUBLIC/SHA256SUMS` und im Manifest (`sha256`, `full_package_sha256`). Das obige Beispiel zeigt das Format für signierte Pakete.

### Signaturprüfung (seit 4.2.9)

| Zustand | Vorabprüfung „Signaturprüfung Core-Updates“ | Core-Installation |
|---|---|---|
| kein Vertrauensanker (Auslieferungszustand seit 4.2.9, auch in 4.2.23), kein Modus gesetzt | Info „Kein Vertrauensanker hinterlegt“ | wie 4.2.0: nur SHA-256; Audit `updates.install.signature_unverified` |
| Anker vorhanden (Standard `enforce`) | OK „Erzwungen (n gültige Schlüssel)“; Zeile „Paketsignatur“ am Core-Update | nur mit gültiger Signatur; sonst gesperrt bzw. Abbruch vor dem Entpacken, Audit `updates.install.signature_rejected` |
| alle Anker abgelaufen/widerrufen/fehlerhaft oder sodium fehlt | Hinweis | gesperrt (manuelles Update mit dem Vollpaket) |
| `CMS_UPDATE_SIGNATURE_MODE` = `warn` | Hinweis (auch in der Warnzentrale) | installiert, Fehler nur protokolliert |
| `CMS_UPDATE_SIGNATURE_MODE` = `off` | Hinweis (auch in der Warnzentrale) | ohne Signaturprüfung |
| `CMS_UPDATE_SIGNATURE_MODE` = `enforce` ohne Anker | Hinweis | gesperrt |

Die Vorabprüfung prüft die Signatur bereits gegen Version und Prüfsumme aus dem Manifest; maßgeblich ist die zweite Prüfung der heruntergeladenen Datei. Unabhängig vom Modus installiert der Updater nur Core-Versionen, die neuer als die installierte sind. Plugins und Themes werden nicht signiert. Schlüsselerzeugung, Rotation, Widerruf und Rollback: [../../core/SECURITY.md](../../core/SECURITY.md) §8a.

### Versionsprüfung der Update-Quelle

Seit 4.3.6 (UPD-07) übernimmt die Update-Prüfung im Admin (wie `update:check` auf der Konsole) aus dem Marktplatz-Feed und aus dem GitHub-Tag (`v` bzw. `V` davor wird entfernt) nur Versionen der Form `x.y.z` (je Teil höchstens vier Ziffern). Eine andere Angabe (`4.3.6-rc1`, Leerzeichen, Zeilenumbruch, Markup) wird mit dem bereinigten Wert im Log-Kanal `updates.service` protokolliert; die Seite meldet „Die Update-Quelle meldet keine gültige Versionsnummer (erwartet x.y.z); Update vorerst nicht verfügbar.“ und bietet kein Update an. `update:check` endet dann mit dem Code `update_version_invalid`.

### Installation (`install_core`, `install_plugin`, `install_theme`)

1. **Preflight:** Systemvoraussetzungen, Schreibrechte, mindestens 1 GB freier Speicher (Warnung unter 2 GB), keine laufende Update-Sperre; blockiert eine Zeile, bleibt der Knopf gesperrt.
2. **Download** nur von erlaubten Hosts.
3. **Integrität:** Ohne gültige SHA-256-Prüfsumme (64 Hex-Zeichen) wird abgebrochen (`updates.install.integrity_hash_missing`); abweichender Hash bricht ebenfalls ab. Beim Core folgen vor dem Öffnen des Archivs die Versionsprüfung (nur neuere Versionen, `updates.install.core_not_newer`) und die Signaturprüfung (siehe oben).
4. **Entpacken** mit Grenzen: 5000 Einträge, 256 MB je Datei, 512 MB entpackt. Seit 4.3.5 lehnt der Updater ein Paket mit doppelten Einträgen oder mit einer Datei und einem Ordner gleichen Namens vor dem Entpacken ab. Seit 4.2.9 wird jede entpackte Datei auf Größe und CRC32 geprüft; ein voller Datenträger oder ein beschädigter Eintrag bricht vor dem Austausch ab.
5. **Austausch:** Beim Core bleiben `backups/`, `cache/`, `config/`, `config.php`, `logs/`, `marketplace/`, `private/` und `uploads/` unangetastet; ein Paket, das einen dieser Pfade enthält, wird abgelehnt. Seit 4.3.6 entfernt bzw. ersetzt der Updater auf der obersten Ebene nur Einträge, die zum Core gehören: die in `core/core-root-entries.json` der installierten Version und des Pakets genannten (`entries` = ausgelieferte Einträge, `obsolete` = früher ausgelieferte), dazu eine eingebaute Liste und die Einträge des Pakets. Alles andere im CMS-Verzeichnis bleibt stehen, etwa `.well-known/` (ACME, `security.txt`), `.user.ini`, `robots.txt`, `favicon.ico`, Verifizierungsdateien von Suchmaschinen, `sitemap.xml` oder eigene Ordner; bis 4.3.5 wanderten sie ins Rollback-Verzeichnis und wurden gelöscht. Weicht die installierte `.htaccess` von der des Pakets ab (eigene `RewriteBase`, Weiterleitungen, PHP-Werte), gilt danach die neue, und die alte bleibt als `.htaccess.bak-<Version>` im CMS-Verzeichnis liegen (bei gleichem Inhalt keine weitere Sicherung). Die Vorabprüfung (Zeile `htaccess_backup`, Code `htaccess_customized`, Profile `general` und `update`) und damit die Warnzentrale melden die Sicherung, bis sie gelöscht ist: eigene Anpassungen in die neue `.htaccess` übernehmen, dann die Sicherung löschen. Webserver liefern `.htaccess.bak-*` nicht aus (`.htaccess`; nginx sperrt Punktdateien). Scheitert der Tausch, wird die Sicherung wieder entfernt. `marketplace/` enthält auf Marketplace-Hosts die Feeds des Plugins cms-marketplace und die veröffentlichten Pakete. Der Updater von 4.0.0 kennt diesen Schutz noch nicht und löscht `marketplace/` beim Update auf 4.1.0: Marketplace-Hosts sichern den Ordner vorher. In `plugins/` und `themes/` ersetzt das Update nur die mitgelieferten Ordner (`cms-importer`, `cms-default`); nachinstallierte Plugins und eigene Themes bleiben erhalten und werden bei einem Fehler mit zurückgerollt. Das gilt ab 4.0.0. Beim Update von 3.x auf 4.0.0 arbeitet noch der Updater der alten Version und ersetzt beide Ordner vollständig: Plugins und Themes, die nicht im Paket enthalten sind, vorher sichern und danach wieder einspielen. Die Plugins `cms-feed`, `cms-downloads` und `cms-contact` sind ab 4.0.0 Teil des Cores; ihre Daten werden aus der Datenbank und `uploads/` übernommen und brauchen keine Plugin-Dateien mehr.
6. Während des Austauschs liefert die Website über `cache/.update.lock` (höchstens 300 s) eine Wartungsantwort; scheitert das Update, wird die Sperre seit 4.2.9 sofort entfernt und der Rollback stellt nur die kopierten Dateien wieder her. Seit 4.3.4 schreibt der Core-Tausch vorher zusätzlich das Tauschjournal `cache/.update-swap.json` (siehe [Abbruch und Wiederherstellung](#abbruch-und-wiederherstellung)).
7. Es läuft immer nur eine Installation (Sperre `update-install`, seit 4.3.0 über die gemeinsame Sperrverwaltung; die Datei `cache/.update-install.lock` aus 4.2 wird für den Übergang mitgehalten). Eine zweite bricht vor dem Download ab. Seit 4.3.4 räumt jede Installation unter dieser Sperre zuerst Reste abgebrochener Läufe auf (siehe unten); ein Core-Update startet nicht, solange ein Tauschjournal liegt.
8. Protokoll in der Update-Historie und im Audit-Log. Der Bootstrap erkennt beim nächsten Aufruf geänderte Dateien und wärmt den OPcache für die 30 wichtigsten Dateien vor (`OpcacheWarmupService::maybeWarmAfterDeploy()`).

### Datenbank-Update (`run_database_update`)

`DatabaseUpdateRunner::run()` führt die idempotenten `CREATE`/`ALTER`-Migrationen von `SchemaManager`/`MigrationManager` erneut aus (es werden keine Daten gelöscht) und schreibt danach `installed_cms_version`, `installed_cms_schema_version` und `db_schema_version`. Ein **Downgrade** (Datenbank neuer als Code) wird nicht automatisch ausgeführt. Seit 4.2.9 werden gescheiterte Migrationsschritte in der Option `db_migration_failures` festgehalten; Integritätsprüfung und Datenbank-Update melden sie, und das Update bleibt ausstehend, bis ein fehlerfreier Lauf sie löscht.

Seit 4.3.0 läuft das Datenbank-Update unter der Sperre `schema`. Ein zweiter gleichzeitiger Lauf (Admin-Seite, `CMS/update.php` auf der Konsole) bricht vor jeder Änderung mit „Ein Datenbank-Update läuft bereits seit …“ ab (`error_code` `lock_active`; seit 4.3.3 auch während einer Wiederherstellung, Meldung „Eine Wiederherstellung läuft bereits seit …“, und während einer Tabellenreparatur unter *System → Diagnose (Datenbank)*); auf der Konsole endet `CMS/update.php` dann mit Exit-Code 75 statt 1, damit Deploy-Skripte den Lauf später wiederholen können. Ist die Sperrdatei nicht anlegbar, lautet der Code `lock_unavailable` (Exit-Code 1). Jeder Lauf schreibt seit 4.3.0 ein Audit (`system.schema.updated` mit altem und neuem Schema bzw. `system.schema.update_failed`, Schwere `critical`) und bei einem Fehler einen Eintrag im Log-Kanal `schema`; ein Lauf, der an der belegten Sperre scheitert, zählt nicht. Auf der Konsole gibt es dafür `php CMS/cli.php schema:status` und `schema:update` (optional mit `--backup`), dazu `update:check` und `update:preflight` mit denselben Prüfungen wie diese Seite ([../../core/CLI.md](../../core/CLI.md#datenbank-und-update)); `CMS/update.php` auf der Konsole ist ein Alias und schreibt seitdem zusätzlich den Eintrag `cli.schema:update`. Seit 4.3.2 prüft `CMS/update.php` vor jedem Datenbankzugriff die Update-Sperre `cache/.update.lock`: Während eines Core-Updates endet es auf der Konsole mit Exit-Code 75 (`error_code` `update_in_progress`, auch mit `--status`), im Web mit 503. Seit 4.3.3 gelten auch die root-Sperre von `cli.php` (vor dem Öffnen der Datenbank, Exit-Code 4, `--allow-root` übergeht sie) und beim Lauf die Vorprüfung `schema` (Exit-Code 3); Hinweise der Vorprüfung stehen auf STDERR, das JSON bleibt wie in 4.2. Deshalb als Benutzer des Webservers starten (`sudo -u www-data php CMS/update.php`). Die automatische Migration beim ersten Request nach dem Tausch der Dateien läuft seit 4.3.3 unter derselben Sperre `schema` und wird übersprungen, solange ein Datenbank-Update oder eine Wiederherstellung läuft (`CMS_SCHEMA_BOOTSTRAP_LOCK` = false in `config/app.php` schaltet das ab). Meldet die Vorprüfung eines Konsolenbefehls (`schema:update`, `backup:create` …) die Update-Sperre, endet er seit 4.3.2 mit Exit-Code 75 statt 3, wie `cli.php` selbst.

### Abbruch und Wiederherstellung

Seit 4.3.4 (Audit 4.2 AP-09.3 INFO-4). Der Core-Tausch besteht aus vielen `rename()`-Schritten: Alte Einträge wandern in `365cms_upd_backup_<hex>` neben dem CMS-Verzeichnis, neue kommen aus `365cms_upd_stage_<hex>`. Stirbt der Prozess dazwischen (OOM-Kill, Neustart, PHP-FPM-Reload mit Zeitlimit), lief bis 4.3.3 nach 5 Minuten ein halber Core los (Fehler 500 oder, schlimmer, eine Migration auf halbem Stand).

- **Tauschjournal:** Vor dem ersten `rename()` schreibt der Updater `cache/.update-swap.json` (Versionen, Ziel-, Staging- und Rollback-Verzeichnis, Plan der Einträge; atomar per Temp-Datei, `fsync`, `rename`). Nach Erfolg oder vollständigem Rückfall wird es gelöscht; bei unvollständigem Rückfall bleibt es liegen.
- **Sperre ohne Ablauf:** Solange das Journal liegt, antworten `index.php`, `cron.php`, `orders.php` und `update.php` im Web mit 503 „Update unterbrochen – Wiederherstellung erforderlich“ (`Retry-After: 120`, API und `cron.php` als JSON mit `update_interrupted`), auf der Konsole enden sie und `cli.php` mit Exit-Code 75 und dem Hinweis auf `update-recover.php` (`cli.php --json`: `errors[0].code` = `update_interrupted`). Das gilt unabhängig von `cache/.update.lock`. Die Vorprüfung meldet die Zeile `update_swap` (Profile `general`, `update`, `schema`) als `blocked` (`update_interrupted`); ein neues Core-Update wird abgelehnt.
- **Wiederherstellung ohne Core:** `sudo -u www-data php CMS/update-recover.php` zeigt den Stand je Eintrag (ändert nichts). `--rollback` stellt den alten Stand her (empfohlen; wegen der Sperre kann seit dem Abbruch keine Migration gelaufen sein), `--forward` setzt den neuen Stand fertig ein (danach `php CMS/cli.php schema:update`). Ist der Tausch schon vollständig und nur das Aufräumen abgebrochen (Phase `swapped`), geht nur `--forward`. Danach sind Journal, `cache/.update.lock`, Rollback- und Staging-Verzeichnis entfernt; den OPcache sicher leert erst ein Reload von PHP-FPM. Die Datei lädt weder `core/` noch Konfiguration oder Datenbank, prüft das Journal streng (Ziel = dieses CMS-Verzeichnis, Rollback und Staging direkt daneben mit festem Namen, keine Laufzeitpfade wie `config/` oder `uploads/` im Plan) und braucht die freie Sperre `update-install` (sonst Exit-Code 75). Exit-Codes: 0 erledigt bzw. nichts zu tun, 1 Fehler (Journal bleibt), 4 als root ohne `--allow-root`, 64 unbekannte Option, 75 Update läuft noch; `--json` gibt das Ergebnis als JSON aus. Im Web antwortet sie mit 404, `.htaccess` und das nginx-Beispiel sperren sie zusätzlich.
- **Nur FTP, keine Konsole:** Inhalt von `365cms_upd_backup_<hex>/root` (neben dem CMS-Verzeichnis) zurück nach `CMS/` kopieren, vorhandene Einträge dabei überschreiben, danach `cache/.update-swap.json` und `cache/.update.lock` löschen und `365cms_upd_backup_<hex>` sowie `365cms_upd_stage_<hex>` entfernen. Hat noch eine Version bis 4.3.5 das Update ausgeführt (Update auf 4.3.6), liegt der alte Stand direkt in `365cms_upd_backup_<hex>`, ohne `root/`; `cache/.update-swap.json` nennt unter `backup` den richtigen Ordner.
- **Notausgang:** `cache/.update-swap.json` von Hand löschen stellt das Verhalten bis 4.3.3 her (nach Ablauf der Wartungssperre bootet, was gerade im CMS-Verzeichnis liegt). Nicht empfohlen.
- **Plugins und Themes (NEW-UM-02):** Ihr Tausch braucht nur zwei `rename()`. Seit 4.3.4 liegt das alte Verzeichnis dabei als Unterordner im Rollback-Container (`plugins/365cms_upd_backup_<hex>/<slug>`). Namen mit dem Präfix `365cms_upd_` erscheinen nie als Plugin oder Theme (bis 4.3.3 erschien ein solcher Rest als zweites, aktivierbares Plugin). Das nächste Update (Core, Plugin oder Theme) schiebt unter der Sperre `update-install` ein fehlendes Plugin oder Theme aus dem Rest zurück (auch im Layout bis 4.3.3, erkannt an `<slug>.php` mit „Plugin Name:“) und protokolliert das (Log-Kanal `updates.service`). Staging-Reste werden gelöscht, leere Rollback-Reste ebenso. Rollback-Reste mit Inhalt, die nicht zurückgeschoben werden können (das Ziel existiert), bleiben liegen, werden per `.htaccess` gesperrt und protokolliert; Inhalt prüfen und danach von Hand löschen. Reste neben dem CMS-Verzeichnis (dort liegen ggf. auch andere Installationen) behandelt der Updater erst ab einem Alter von 6 Stunden.
- **Sperre der Arbeitsverzeichnisse (seit 4.3.6, FILES-08):** Staging- und Rollback-Verzeichnisse (`365cms_upd_stage_<hex>`, `365cms_upd_backup_<hex>`, neben dem CMS-Verzeichnis bzw. in `plugins/` und `themes/`) erhalten schon beim Anlegen eine `.htaccess` mit `Require all denied`; das Paket wird in den Unterordner `package/` des Staging-Verzeichnisses entpackt. Bis 4.3.5 kam die Sperre erst beim Aufräumen, ein abgebrochenes Update ließ PHP-Dateien der alten Version per Web erreichbar. Beim Core-Tausch liegen die alten Einträge eine Ebene tiefer in `365cms_upd_backup_<hex>/root/`; die Sperre steht im Container darüber. So bleibt die gesicherte `.htaccess` des CMS-Verzeichnisses für den Rückfall unverändert, und `install.php`, `update.php` oder `admin/` der alten Fassung sind trotzdem gesperrt. Im Tauschjournal steht `backup` = `…/365cms_upd_backup_<hex>/root`; `update-recover.php` versteht beide Formen und entfernt danach den ganzen Container. Bis 4.3.5 lagen die Einträge direkt im Container, und mit einer `.htaccess` im CMS-Verzeichnis entfiel die Sperre. Die Namensregel in `CMS/.htaccess` (`365cms_upd_(stage|backup)_`) wirkt nur für `plugins/` und `themes/`, nicht für Ordner neben dem CMS-Verzeichnis; nginx: `location ~ /365cms_upd_(?:stage|backup)_` gilt überall.
- **Erkennung:** Reste älter als 6 Stunden, die zu keinem Journal gehören, meldet die Vorprüfung als Hinweis (`update_swap`, Code `update_leftovers`). Seit 4.3.5 zeigt sie auch das Sicherheits-Audit (Zeile „Reste abgebrochener Updates“: Warnung; ein offenes Tauschjournal ist dort kritisch) und der Konsolenbefehl `status` (`data.update_leftovers` mit Name, Art, Alter in Stunden und `has_files`, dazu eine Warnung).
- **Grenzen der Prüfung:** Der Abbruch mitten im Tausch ist mit SIGKILL an mehreren `rename()`-Schritten geprüft (Core und Plugin). Diese Fälle brauchen `strace` neben dem PHP, das die Tests ausführt; fehlt es (etwa im Docker-Image mit PHP 8.5), werden sie mit Hinweis übersprungen. Die Sperre der Einstiegsdateien und die Vorprüfungszeile sind auch ohne `strace` geprüft. Ein Abbruch in der Phase `swapped` (Tausch fertig, Rollback-Verzeichnis wird gelöscht) ist im Code und in `update-recover.php --forward` behandelt, aber nicht per SIGKILL getestet, weil das Aufräumen `unlink`/`rmdir` statt `rename()` nutzt.

### Empfohlener Ablauf

1. Backup erstellen ([BACKUP.md](BACKUP.md)).
2. `check_updates`, Release-Notizen lesen ([../../../Changelog.md](../../../Changelog.md)).
3. Core aktualisieren, dann `run_database_update`, dann Plugins und Theme.
4. Sicherheits-Audit und Systemprüfung ausführen.

### Verwandte Dokumente

[BACKUP.md](BACKUP.md) · [../plugins/UPDATES.md](../plugins/UPDATES.md) · [../../INSTALLATION.md](../../INSTALLATION.md)
