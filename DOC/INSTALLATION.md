# 365CMS Projektdokumentation | INSTALLATION
> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable | **Update:** 2026-12-14

## Table of contents | Inhaltsverzeichnis

- [Overview](#overview--überblick)
- [Requirements](#requirements--systemvoraussetzungen)
- [Target layout](#target-layout--zielstruktur-beim-deployment)
- [Database](#database--datenbank-anlegen)
- [Configuration](#configuration--konfiguration-in-cmsconfigappphp)
- [File permissions](#file-permissions--dateirechte)
- [Web server](#web-server--webserver-konfigurieren)
- [First start](#first-start--erster-start)
- [Cron and console](#cron-and-console--cron-und-konsole)
- [Production checklist](#production-checklist--produktions-checkliste)
- [Updates](#updates--aktualisieren)
- [Troubleshooting](#troubleshooting)

---

## Overview | Überblick

**English**

Two practical install paths exist:

1. **Web installer via `CMS/install.php`**  
   The installer checks PHP compatibility, PDO MySQL availability, and write access for `CMS/config/app.php`. It collects database, site, and admin data, writes `CMS/config/app.php`, creates the schema through `CMS\SchemaManager` (`SCHEMA_VERSION = v27`), and creates the first administrator.
2. **Repository checkout / manual setup**  
   Edit `CMS/config/app.php` directly. Replace every placeholder and every security key.

The installer is the preferred path for a fresh deployment. After a successful install it writes `config/install.lock` and answers further calls with HTTP 403; remove `install.php` from public deployments anyway or block it in the web server. Only signed-in administrators with the capability `manage_settings` can still open it; since 4.3.6 the MFA requirement and an expired password apply there as on `update.php`, and a reinstall over the web (steps 2 to 5) first asks for the administrator's password (valid for 15 minutes).

The installer has six steps:

1. System check
2. Database
3. Website and core modules
4. Admin layout: choose the "Classic" or "Structured" admin sidebar. A sketch shows the main entries with the core modules picked in step 3. The choice is stored as option `admin_menu_profile`. It can be changed later under **Settings → Admin menu**, where the sidebar editor also builds a custom layout.
5. Administrator
6. Completion

`CMS/config.php` is a stub. It sets `ABSPATH`, enforces PHP 8.4.1+, and loads `CMS/config/app.php`. If `config/app.php` is missing, the stub sends the visitor to the installer.

The installer session cookie uses `HttpOnly`, `SameSite=Strict`, and `Secure` when HTTPS is detected. Forms use a CSRF token. The admin password help text requires at least 12 characters.

On an existing install the welcome step can run a schema repair / update without wiping data, or a full reinstall that deletes all database tables.

**Deutsch**

Für neue Installationen gibt es zwei praktikable Wege:

1. **Web-Installer über `CMS/install.php`**  
   Der Installer prüft PHP-Kompatibilität, PDO-MySQL und Schreibrechte für `CMS/config/app.php`. Er fragt Datenbank-, Site- und Admin-Daten ab, schreibt `CMS/config/app.php`, erstellt das Schema über `CMS\SchemaManager` (`SCHEMA_VERSION = v27`) und legt den ersten Administrator an.
2. **Repository-Checkout / manuelle Einrichtung**  
   `CMS/config/app.php` direkt bearbeiten. Alle Platzhalterwerte und Security-Keys müssen ersetzt werden.

Der bevorzugte Einstieg für frische Deployments ist der Installer. Nach erfolgreicher Installation schreibt er `config/install.lock` und beantwortet weitere Aufrufe mit HTTP 403; `install.php` trotzdem aus öffentlichen Deployments entfernen oder per Webserver sperren. Danach öffnen ihn nur angemeldete Administratoren mit dem Recht `manage_settings`; seit 4.3.6 gelten dort wie bei `update.php` der MFA-Zwang und ein abgelaufenes Passwort, und eine Neuinstallation über das Web (Schritte 2 bis 5) fragt vorher das Passwort des Administrators ab (gültig 15 Minuten).

Der Installer hat sechs Schritte:

1. Systemprüfung
2. Datenbank
3. Website und Core-Module
4. Admin-Layout: Auswahl der Admin-Sidebar „Klassisch“ oder „Strukturiert“. Eine Skizze zeigt die Hauptpunkte mit den in Schritt 3 gewählten Core-Modulen. Die Wahl wird als Option `admin_menu_profile` gespeichert. Sie lässt sich später unter **Einstellungen → Admin-Menü** ändern; dort entsteht im Sidebar-Editor auch ein eigenes Layout.
5. Administrator
6. Abschluss

Seit 4.4.6 hält der Installer in diesen Fällen an, statt weiterzulaufen:

- **Belegte Datenbank:** Liegen in der Datenbank Tabellen mit dem gewählten Präfix, nennt Schritt 2 sie und verlangt eine ausdrückliche Bestätigung; Schritt 5 löscht sie sonst nicht. Für einen Umzug ist keine Neuinstallation nötig: die bisherige `config/app.php` samt `CMS_ENCRYPTION_KEY` mitnehmen.
- **Fehlende Rechte:** Schritt 2 prüft mit einer Probetabelle `CREATE`, `ALTER`, `INDEX` und `DROP`.
- **Unterordner:** Ein Aufruf aus einem Unterordner und eine Adresse mit Pfad werden abgelehnt.
- **Fehler in Schritt 5:** Die neu geschriebene `config/app.php` wird zurückgenommen; nach dem Beheben der Ursache lässt sich der Schritt wiederholen.

`CMS/config.php` ist ein Stub. Er setzt `ABSPATH`, erzwingt PHP 8.4.1+ und lädt `CMS/config/app.php`. Fehlt `config/app.php`, leitet der Stub zum Installer weiter.

Die Installer-Session nutzt `HttpOnly`, `SameSite=Strict` und bei HTTPS zusätzlich `Secure`. Formulare sind CSRF-geschützt. Der Installer verlangt laut Hilfetext mindestens 12 Zeichen für das Admin-Passwort.

Bei einer bestehenden Installation kann der Willkommensschritt ein Schema-Update ohne Datenverlust oder eine Komplett-Neuinstallation mit Löschen aller Tabellen anbieten.

---

## Requirements | Systemvoraussetzungen

**English**

Enforced in code (`CMS_MIN_PHP_VERSION` in `CMS/config.php`): **PHP 8.4.1+**. Below that, `config.php`, installer, and bootstrap block a normal start. The bundled Symfony 8.1 libraries require PHP 8.4.1, so the code also ships this floor as `CMS\Version::MIN_PHP`; the higher of the two values applies, which keeps older installations (whose `config.php` is not replaced by core updates) working.

The installer welcome screen checks:

- PHP version ≥ required version
- MySQL PDO extension (`pdo_mysql`)
- write permission so `config/app.php` can be created

The installer does **not** encode a MySQL/MariaDB version gate. Database access is PDO MySQL (`mysql:host=…;dbname=…;charset=utf8mb4`). Recommended, because the schema uses `utf8mb4` and `ON DUPLICATE KEY` upserts: MySQL 8.0+ or MariaDB 10.6+. Backup and restore were tested against MariaDB 10.11 and MySQL 8.0 (4.2.18).

After the install, *Systeminfo* (`/admin/info`) lists every PHP extension with the level the code expects (`CMS\Services\EnvironmentInfoService`):

| Component | In code |
|---|---|
| PHP | **8.4.1+** (enforced) |
| Database | MySQL or MariaDB via `pdo_mysql` |
| Web server | Apache 2.4 with rewrite, or Nginx with `try_files` |
| PHP extensions (required) | `pdo_mysql`, `mbstring`, `json`, `openssl`, `ctype`, `fileinfo`, `session`, `dom` |
| PHP extensions (recommended) | `gd` or `imagick` (thumbnails, WebP/AVIF), `curl` (updates, feeds, AI services, webhooks), `zip` (updates, backups, import/export), `intl`, `pdo_sqlite` (search index), `zlib`, `sodium` (passkeys, secrets, update signatures), OPcache |
| PHP extensions (optional) | `exif`, `iconv`, `apcu`, `redis` or `memcached`, `ldap` |
| Memory | not gated in installer |

**Deutsch**

Im Code erzwungen (`CMS_MIN_PHP_VERSION` in `CMS/config.php`): **PHP 8.4.1+**. Darunter blockieren `config.php`, Installer und Bootstrap den normalen Start. Die gebündelten Symfony-8.1-Libraries verlangen PHP 8.4.1, deshalb liefert der Code diese Untergrenze zusätzlich als `CMS\Version::MIN_PHP` mit; es gilt der höhere der beiden Werte. Ältere Installationen, deren `config.php` bei Core-Updates nicht ersetzt wird, laufen damit weiter.

Der Installer-Willkommensbildschirm prüft:

- PHP-Version ≥ erforderliche Version
- MySQL-PDO-Erweiterung (`pdo_mysql`)
- Schreibrecht, damit `config/app.php` erzeugt werden kann

Der Installer prüft **keine** MySQL-/MariaDB-Versionsnummer. Der Datenbankzugriff läuft über PDO MySQL (`mysql:host=…;dbname=…;charset=utf8mb4`). Empfohlen, weil das Schema `utf8mb4` und `ON DUPLICATE KEY`-Upserts nutzt: MySQL 8.0+ oder MariaDB 10.6+. Sicherung und Wiederherstellung wurden gegen MariaDB 10.11 und MySQL 8.0 geprüft (4.2.18).

Nach der Installation zeigt *Systeminfo* (`/admin/info`) jede PHP-Erweiterung mit der Stufe, die der Code erwartet (`CMS\Services\EnvironmentInfoService`):

| Komponente | Im Code |
|---|---|
| PHP | **8.4.1+** (erzwungen) |
| Datenbank | MySQL oder MariaDB über `pdo_mysql` |
| Webserver | Apache 2.4 mit Rewrite oder Nginx mit `try_files` |
| PHP-Erweiterungen (Pflicht) | `pdo_mysql`, `mbstring`, `json`, `openssl`, `ctype`, `fileinfo`, `session`, `dom` |
| PHP-Erweiterungen (empfohlen) | `gd` oder `imagick` (Vorschaubilder, WebP/AVIF), `curl` (Updates, Feeds, KI-Dienste, Webhooks), `zip` (Updates, Backups, Import/Export), `intl`, `pdo_sqlite` (Suchindex), `zlib`, `sodium` (Passkeys, Secrets, Update-Signaturen), OPcache |
| PHP-Erweiterungen (optional) | `exif`, `iconv`, `apcu`, `redis` oder `memcached`, `ldap` |
| Arbeitsspeicher | im Installer nicht geprüft |

---

## Target layout | Zielstruktur beim Deployment

**English**

In production the contents of `CMS/` are typically the web root.

| Path | Role |
|---|---|
| `CMS/index.php` | public entry |
| `CMS/config.php` | stub, loads `config/app.php`, enforces PHP 8.4.1+ |
| `CMS/config/app.php` | real configuration |
| `CMS/install.php` | installer entry (remove after install) |
| `CMS/cron.php` | cron / background entry |
| `CMS/cli.php` | console (since 4.3.0, CLI only; the web server must not serve it) |
| `CMS/update.php` | update entry |
| `CMS/orders.php` | orders entry |
| `CMS/core/` | bootstrap, router, database, services |
| `CMS/admin/` | admin entry points and modules |
| `CMS/member/` | member area |
| `CMS/themes/` | active themes (`cms-default`) |
| `CMS/plugins/` | installed plugins (`cms-importer`) |
| `CMS/assets/` | runtime CSS, JS, bundled libraries |
| `CMS/backups/` | local backups |
| `CMS/logs/` | log files (`LOG_PATH`) |
| `CMS/cache/` | runtime cache |
| `CMS/uploads/` | public uploads |
| `CMS/marketplace/` | Marketplace host only (e.g. 365cms.de): feeds and packages written by the marketplace plugin; **kept untouched by core updates** |

**Deutsch**

In produktiven Installationen ist in der Regel der Inhalt von `CMS/` das Webroot.

| Pfad | Zweck |
|---|---|
| `CMS/index.php` | Frontend-Einstieg |
| `CMS/config.php` | Stub, lädt `config/app.php`, erzwingt PHP 8.4.1+ |
| `CMS/config/app.php` | echte Konfiguration |
| `CMS/install.php` | Installer-Einstieg (nach der Installation entfernen) |
| `CMS/cron.php` | Cron-/Hintergrund-Einstieg |
| `CMS/cli.php` | Konsole (seit 4.3.0, nur Kommandozeile; der Webserver darf sie nicht ausliefern) |
| `CMS/update.php` | Update-Einstieg |
| `CMS/orders.php` | Bestell-Einstieg |
| `CMS/core/` | Bootstrap, Router, Datenbank, Services |
| `CMS/admin/` | Admin-Einstiegspunkte und Module |
| `CMS/member/` | Mitgliederbereich |
| `CMS/themes/` | aktive Themes (`cms-default`) |
| `CMS/plugins/` | installierte Plugins (`cms-importer`) |
| `CMS/assets/` | Runtime-CSS, -JS, gebündelte Bibliotheken |
| `CMS/backups/` | lokale Backups |
| `CMS/logs/` | Log-Dateien (`LOG_PATH`) |
| `CMS/cache/` | Laufzeit-Cache |
| `CMS/uploads/` | öffentliche Uploads |
| `CMS/marketplace/` | nur auf Marketplace-Hosts (z. B. 365cms.de): vom Marketplace-Plugin geschriebene Feeds und Pakete; **bleibt bei Core-Updates unangetastet** |

---

## Database | Datenbank anlegen

**English**

Create an empty UTF-8 database, then let the installer or `SchemaManager` create tables.

```sql
CREATE DATABASE cms365 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'cms365user'@'localhost' IDENTIFIED BY 'SICHERES_PASSWORT';
GRANT ALL PRIVILEGES ON cms365.* TO 'cms365user'@'localhost';
FLUSH PRIVILEGES;
```

Core tables are created with `CREATE TABLE IF NOT EXISTS` by `CMS\SchemaManager`. Default table prefix is `cms_` (`DB_PREFIX`). Default charset is `utf8mb4` (`DB_CHARSET`).

The installer can also run a schema repair on an existing database without deleting content.

**Deutsch**

Eine leere UTF-8-Datenbank anlegen. Tabellen erzeugt anschließend der Installer bzw. `SchemaManager`.

```sql
CREATE DATABASE cms365 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'cms365user'@'localhost' IDENTIFIED BY 'SICHERES_PASSWORT';
GRANT ALL PRIVILEGES ON cms365.* TO 'cms365user'@'localhost';
FLUSH PRIVILEGES;
```

Die Kern-Tabellen werden mit `CREATE TABLE IF NOT EXISTS` durch `CMS\SchemaManager` angelegt. Standardpräfix ist `cms_` (`DB_PREFIX`). Standardzeichensatz ist `utf8mb4` (`DB_CHARSET`).

Der Installer kann auf einer bestehenden Datenbank auch eine Schema-Reparatur ohne Inhaltslöschung ausführen.

---

## Configuration | Konfiguration in `CMS/config/app.php`

**English**

`CMS/config/app.php` is a **template with placeholders**. `install.php` is supposed to overwrite it with real values and keys from `random_bytes(32)`. Do not commit real credentials.

If you configure by hand, replace **every** placeholder.

| Constant | Purpose |
|---|---|
| `CMS_DEBUG` | debug mode (production: `false`) |
| `CMS_ASSETS_MINIFIED` | optional, since 4.3.6: default `true`; the admin and the editor load the minified own assets (`*.min.css`, `*.min.js`) and the icon subset `tabler-icons.admin.css`. `false` → always the sources and the full icon file (as with `CMS_DEBUG`) |
| `CMS_DEBUG_LOG_ALL_QUERIES` | optional, not set by default (= off): only together with `CMS_DEBUG = true`, writes **every** database query with its SQL text, parameters and duration to the debug log (`logs/debug-YYYY-MM-DD.log`); without it, debug mode logs only queries of 75 ms or more. Produces large log files quickly, and the parameters contain personal data (e-mail addresses, names, IP addresses, form contents); only parameters with names such as `password` or `token` are masked. Use briefly for troubleshooting, never in production, and delete the log afterwards |
| `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` | database |
| `DB_CHARSET` | default `utf8mb4` |
| `DB_COLLATE` | optional, not set by default: collation of the temporary database that the backup check with test restore (*Werkzeuge → Backups*, button "Dry-Run"; `php cli.php backup:verify`) creates for importing the dump (`CREATE DATABASE … CHARACTER SET <DB_CHARSET> COLLATE <DB_COLLATE>`); unset or empty → the server's default collation for `DB_CHARSET`. Set it (e.g. `utf8mb4_unicode_ci`) if the server default does not match the collation of your tables. It does not change existing tables, new installs or the backup files |
| `DB_PREFIX` | default `cms_` |
| `AUTH_KEY`, `SECURE_AUTH_KEY`, `NONCE_KEY` | security keys |
| `SITE_NAME` | site name |
| `SITE_URL` | full base URL **without trailing slash and without a subdirectory** (comment in `app.php`) |
| `SITE_URL_PATH` | base path of the installation for routing, default `/`. The router removes this prefix from the request path, and the sign-in hop of the Entra login puts it in front of the relative callback path. Installer and configuration rebuild always write `/`; since `SITE_URL` must not contain a subdirectory, leave it at `/` |
| `ADMIN_EMAIL` | admin address |
| `CMS_VERSION` | set from `\CMS\Version::CURRENT` |
| `CORE_PATH`, `THEME_PATH`, `PLUGIN_PATH`, `UPLOAD_PATH`, `ASSETS_PATH` | paths |
| `LOG_PATH`, `CMS_ERROR_LOG` | logging |
| `DEFAULT_THEME` | default `cms-default` |
| `MAX_LOGIN_ATTEMPTS` | default `5` |
| `LOGIN_TIMEOUT` | default `300` seconds |
| `CMS_SAFE_MODE` | not set; `true` loads no plugins for the whole website (since 4.4.3, [emergency access](admin/plugins/PLUGINS.md#fehlerschutz-und-abgesicherter-modus-seit-443)) |
| `CMS_HTTPS_REDIRECT_STRATEGY` | default `upstream` |
| `CMS_HSTS_MODE` | default `https-only` |
| `CMS_HSTS_MAX_AGE` | default `31536000` |
| `CMS_CLI_STRAY_OUTPUT` | optional, since 4.3.3: stray output of plugins in the console (`echo`, displayed PHP warnings); unset or `capture` → captured and reported as a warning (never on STDOUT), `passthrough` → in text and quiet mode unchanged on STDOUT as up to 4.3.2. `--json` is always captured, see [core/CLI.md](core/CLI.md#json-ausgabe) |
| `LDAP_*` | optional LDAP / Active Directory; `LDAP_TIMEOUT` (since 4.2.20, seconds, 1 to 60, default 5) limits connect, StartTLS, bind and search; `LDAP_LOCKOUT_THRESHOLD` (since 4.3.2, 0 = off, at most 10, default 3) and `LDAP_LOCKOUT_WINDOW` (since 4.3.2, 60 to 7200 seconds, default 1800) set the per-directory-account lock of the company-account login; `LDAP_UID_ATTRIBUTE` (since 4.3.3, default `auto` = `objectGUID`, otherwise `entryUUID`; another attribute name such as `nsUniqueId`; `none` = off) selects the stable directory ID used to match local accounts ([admin/users-groups/AUTH-SETTINGS.md](admin/users-groups/AUTH-SETTINGS.md#anmeldung-mit-firmenkonto-seit-430)) |
| `CMS_TRUSTED_PROXIES` | optional: trusted reverse proxies / CDNs for the client IP (IPs, CIDR ranges or `cloudflare`, `private`, `auto`, `*`, `off`); takes precedence over the admin setting under *Settings → Firewall* |
| `JWT_SECRET`, `JWT_TTL`, `JWT_ISSUER` | API JWT: Bearer login for `/api/*` (`POST /api/v1/auth/token`) is active only with an explicit `JWT_SECRET` of at least 32 characters; `JWT_TTL` default `3600`, `JWT_ISSUER` default `SITE_URL` |
| `SMTP_*` | mail; empty `SMTP_HOST` falls back to `mail()` |
| `CMS_ENCRYPTION_KEY` | since 4.0.0: key for encrypted settings secrets, TOTP secrets and backups (generated by `install.php`; empty → derived from `AUTH_KEY`/`SECURE_AUTH_KEY`). Keep a copy apart from database and backups |
| `CMS_ENCRYPTION_KEYS_PREVIOUS` | since 4.0.0: former keys, comma-separated, for key rotation |
| `CMS_BACKUP_PATH` | since 4.0.0: backup directory (empty → `CMS/backups/`); recommended: absolute path outside the web root, see [admin/system-settings/BACKUP.md](admin/system-settings/BACKUP.md) |
| `CMS_COMMUNITY_RECOUNT_HINT` | optional, since 4.3.3: `false` turns off the one-time notice "Community-Zähler neu berechnen" (warning in `php cli.php status`, admin system notice, community overview) shown after an update from a version before 4.3.0. Unset → notice on until a complete `community:recount` or until dismissed under *Community → Overview* |
| `CMS_LOCK_PATH` | optional, since 4.3.0: directory for the lock files of cron, mail queue and maintenance jobs; empty → `CMS/cache/locks/`. Must be local storage shared by web server and console (`flock` is unreliable on NFS) and used by 365CMS alone, e.g. `/var/lib/365cms/locks`, never `/run/lock`, `/var/lock` or `/tmp`: lock files of other software with the same name would collide, and the retention rule `lock_files` (since 4.3.2) removes free 365CMS lock files there that have been unused for 30 days (since 4.3.3 only recognisable 365CMS lock files; other files stay and are reported); created with mode 0775, lock files 0660 (since 4.3.2; older 0664 files are tightened by their owner on next use). Never world-writable: since 4.3.3 lock jobs refuse a world-writable directory (`lock_dir_insecure`, `php CMS/cli.php check` reports it as blocked); a directory owned by the PHP user without sticky bit is tightened to 0775 (2775) on first use. Symbolic links, hard links and non-files in place of a lock file are refused. `php CMS/cli.php check` warns if the directory lies on NFS/SMB or if permissions or group do not match |
| `CMS_LOCK_ALLOW_WORLD_WRITABLE` | optional, since 4.3.3: `true` allows a world-writable lock directory again (behaviour up to 4.3.2, `check` then only warns). Only as a stopgap until the permissions are fixed with `chmod o-w` |
| `CMS_SCHEMA_BOOTSTRAP_LOCK` | optional, since 4.3.3: `false` lets the automatic migration on the first request after an update run without the `schema` lock (behaviour up to 4.3.2). Default: it runs under the lock and is skipped while a database update or a restore holds it. Repair and diagnose actions always take the lock |
| `CMS_PAYMENT_WEBHOOK_SLOTS` | optional, since 4.3.4: how many Mollie webhooks are processed at the same time (integer 0 to 32, default `4`, `0` = no limit). Further calls get `503` with `Retry-After: 60` and are retried by Mollie; uses lock files in the lock directory, see [admin/subscription/PAYMENTS.md](admin/subscription/PAYMENTS.md) |
| `CMS_MAX_IMAGE_PIXELS` | optional, since 4.2.6: maximum pixel count (width × height) for raster images before decoding; default `50000000` (50 megapixels), minimum `1000000`. Larger uploads are rejected (`image_too_large`) |
| `CMS_MEMBER_UPLOAD_QUOTA_MB` | optional, since 4.2.6: storage quota per member for uploads below `member/user-<id>/` (since 4.3.6 together with Editor.js images below `editorjs/user-<id>/`) in MB; default `200`, `0` = no limit. Administrators are not limited. Uploads beyond the quota are rejected (`upload.member_quota_exceeded`) |
| `CMS_PRIVATE_PATH` | since 4.0.0: private storage for protected downloads, form uploads and import/export files (`PrivateStorageService`); absolute path, empty or relative → `CMS/private/`. Recommended: outside the web root. Every folder gets `.htaccess` (`Require all denied`) and an empty `index.html` |
| `CMS_UPDATE_SIGNATURE_MODE` | since 4.2.9, optional: signature check of core update packages, `enforce` \| `warn` \| `off`; unset → `enforce` as soon as a trust anchor exists, otherwise SHA-256 only as in 4.2.0. Since 4.2.21 packages ship unsigned and no anchor is shipped, so the SHA-256 check applies. Set `warn`/`off` only temporarily, see [core/SECURITY.md](core/SECURITY.md) §8a |
| `CMS_UPDATE_TRUST_ANCHORS` | since 4.2.9, optional: additional Ed25519 public keys for core updates or revocations of shipped keys (list of `key_id`, `public_key`, `valid_from`, `valid_until`, `revoked`), see [core/SECURITY.md](core/SECURITY.md) §8a |

Example for a key:

```php
bin2hex(random_bytes(32))
```

Timezone in the template is `Europe/Berlin`; the site timezone under *Settings → General* takes precedence.

**Deutsch**

`CMS/config/app.php` ist ein **Template mit Platzhaltern**. `install.php` soll die Datei mit echten Werten und Keys aus `random_bytes(32)` überschreiben. Keine echten Credentials committen.

Bei manueller Einrichtung **alle** Platzhalter ersetzen.

| Konstante | Zweck |
|---|---|
| `CMS_DEBUG` | Debug-Modus (Produktion: `false`) |
| `CMS_ASSETS_MINIFIED` | optional, seit 4.3.6: Standard `true`; Admin und Editor laden die minifizierten eigenen Assets (`*.min.css`, `*.min.js`) und die Icon-Teilmenge `tabler-icons.admin.css`. `false` → immer die Quellen und die vollständige Icon-Datei (wie mit `CMS_DEBUG`) |
| `CMS_DEBUG_LOG_ALL_QUERIES` | optional, standardmäßig nicht gesetzt (= aus): nur zusammen mit `CMS_DEBUG = true` schreibt das CMS **jede** Datenbankabfrage mit SQL-Text, Parametern und Laufzeit ins Debug-Log (`logs/debug-JJJJ-MM-TT.log`); ohne den Schalter protokolliert der Debug-Modus nur Abfragen ab 75 ms. Erzeugt schnell große Logdateien, und die Parameter enthalten personenbezogene Daten (E-Mail-Adressen, Namen, IP-Adressen, Formularinhalte); maskiert werden nur Parameter mit Namen wie `password` oder `token`. Nur kurz zur Fehlersuche einschalten, nie in Produktion, das Log danach löschen |
| `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` | Datenbank |
| `DB_CHARSET` | Standard `utf8mb4` |
| `DB_COLLATE` | optional, standardmäßig nicht gesetzt: Kollation der temporären Datenbank, die die Backup-Prüfung mit Probe-Wiederherstellung (*Werkzeuge → Backups*, Schaltfläche „Dry-Run“; `php cli.php backup:verify`) für das Einspielen des Dumps anlegt (`CREATE DATABASE … CHARACTER SET <DB_CHARSET> COLLATE <DB_COLLATE>`); nicht gesetzt oder leer → Standard-Kollation des Servers für `DB_CHARSET`. Setzen (z. B. `utf8mb4_unicode_ci`), wenn der Server-Standard nicht zur Kollation Ihrer Tabellen passt. Ändert weder bestehende Tabellen noch Neuinstallationen oder die Sicherungsdateien |
| `DB_PREFIX` | Standard `cms_` |
| `AUTH_KEY`, `SECURE_AUTH_KEY`, `NONCE_KEY` | Sicherheits-Keys |
| `SITE_NAME` | Site-Name |
| `SITE_URL` | vollständige Basis-URL **ohne Trailing Slash und ohne Unterverzeichnis** (Kommentar in `app.php`) |
| `SITE_URL_PATH` | Basispfad der Installation für das Routing, Standard `/`. Der Router entfernt dieses Präfix aus dem Anfragepfad, die Zwischenseite der Entra-Anmeldung setzt es vor den relativen Callback-Pfad. Eine Neuinstallation schreibt immer `/`; ein von Hand gesetzter Wert bleibt seit 4.4.6 beim Neuaufbau der Konfiguration erhalten. Da `SITE_URL` kein Unterverzeichnis enthalten darf, bei `/` belassen |
| `ADMIN_EMAIL` | Admin-Adresse |
| `CMS_VERSION` | aus `\CMS\Version::CURRENT` |
| `CORE_PATH`, `THEME_PATH`, `PLUGIN_PATH`, `UPLOAD_PATH`, `ASSETS_PATH` | Pfade |
| `LOG_PATH`, `CMS_ERROR_LOG` | Logging |
| `DEFAULT_THEME` | Standard `cms-default` |
| `MAX_LOGIN_ATTEMPTS` | Standard `5` |
| `LOGIN_TIMEOUT` | Standard `300` Sekunden |
| `CMS_SAFE_MODE` | nicht gesetzt; `true` lädt auf der ganzen Website keine Plugins (seit 4.4.3, [Notzugang](admin/plugins/PLUGINS.md#fehlerschutz-und-abgesicherter-modus-seit-443)) |
| `CMS_HTTPS_REDIRECT_STRATEGY` | Standard `upstream` |
| `CMS_HSTS_MODE` | Standard `https-only` |
| `CMS_HSTS_MAX_AGE` | Standard `31536000` |
| `CMS_CLI_STRAY_OUTPUT` | optional, seit 4.3.3: Ausgaben von Plugins neben dem Ausgaberahmen der Konsole (`echo`, angezeigte PHP-Warnungen); nicht gesetzt oder `capture` → abgefangen und als Warnung gemeldet (nie auf STDOUT), `passthrough` → im Text- und Quiet-Modus unverändert auf STDOUT wie bis 4.3.2. `--json` fängt immer ab, siehe [core/CLI.md](core/CLI.md#json-ausgabe) |
| `LDAP_*` | optional LDAP / Active Directory; `LDAP_TIMEOUT` (seit 4.2.20, Sekunden, 1 bis 60, Standard 5) begrenzt Verbindung, StartTLS, Bind und Suche; `LDAP_LOCKOUT_THRESHOLD` (seit 4.3.2, 0 = aus, höchstens 10, Standard 3) und `LDAP_LOCKOUT_WINDOW` (seit 4.3.2, 60 bis 7200 Sekunden, Standard 1800) steuern die Sperre je Verzeichniskonto der Anmeldung mit Firmenkonto; `LDAP_UID_ATTRIBUTE` (seit 4.3.3, Standard `auto` = `objectGUID`, sonst `entryUUID`; ein anderer Attributname wie `nsUniqueId`; `none` = aus) wählt die stabile Verzeichniskennung, über die lokale Konten zugeordnet werden ([admin/users-groups/AUTH-SETTINGS.md](admin/users-groups/AUTH-SETTINGS.md#anmeldung-mit-firmenkonto-seit-430)) |
| `CMS_TRUSTED_PROXIES` | optional: vertrauenswürdige Reverse-Proxys/CDNs für die Client-IP (IPs, CIDR-Bereiche oder `cloudflare`, `private`, `auto`, `*`, `off`); hat Vorrang vor der Admin-Einstellung unter *Einstellungen → Firewall* |
| `JWT_SECRET`, `JWT_TTL`, `JWT_ISSUER` | API-JWT: Bearer-Anmeldung für `/api/*` (`POST /api/v1/auth/token`) nur mit ausdrücklich gesetztem `JWT_SECRET` ab 32 Zeichen; `JWT_TTL` Standard `3600`, `JWT_ISSUER` Standard `SITE_URL` |
| `SMTP_*` | Mail; leerer `SMTP_HOST` fällt auf `mail()` zurück |
| `CMS_ENCRYPTION_KEY` | seit 4.0.0: Schlüssel für verschlüsselte Einstellungs-Secrets, TOTP-Secrets und Backups (erzeugt `install.php`; leer → Ableitung aus `AUTH_KEY`/`SECURE_AUTH_KEY`). Getrennt von Datenbank und Backups aufbewahren |
| `CMS_ENCRYPTION_KEYS_PREVIOUS` | seit 4.0.0: frühere Schlüssel, durch Komma getrennt, für den Schlüsselwechsel |
| `CMS_BACKUP_PATH` | seit 4.0.0: Backup-Verzeichnis (leer → `CMS/backups/`); empfohlen: absoluter Pfad außerhalb des Webroots, siehe [admin/system-settings/BACKUP.md](admin/system-settings/BACKUP.md) |
| `CMS_COMMUNITY_RECOUNT_HINT` | optional, seit 4.3.3: `false` schaltet den einmaligen Hinweis „Community-Zähler neu berechnen“ ab (Warnung in `php cli.php status`, Systemhinweis im Admin, Community-Übersicht), der nach einem Update von einer Version vor 4.3.0 erscheint. Nicht gesetzt → Hinweis bis zu einem vollständigen `community:recount` oder bis zum Ausblenden unter *Community → Übersicht* |
| `CMS_LOCK_PATH` | optional, seit 4.3.0: Verzeichnis für die Sperrdateien von Cron, Mail-Warteschlange und Wartungsaufgaben; leer → `CMS/cache/locks/`. Muss lokaler Speicher sein, den Webserver und Konsole gemeinsam nutzen (`flock` ist auf NFS unzuverlässig), und darf nur von 365CMS genutzt werden, etwa `/var/lib/365cms/locks`, nie `/run/lock`, `/var/lock` oder `/tmp`: Gleichnamige Sperren anderer Software kollidieren, und die Löschfrist `lock_files` (seit 4.3.2) entfernt dort freie Sperrdateien von 365CMS, die 30 Tage unbenutzt sind (seit 4.3.3 nur erkennbare Sperrdateien von 365CMS; andere Dateien bleiben liegen und werden gemeldet); angelegt mit Rechten 0775, Sperrdateien 0660 (seit 4.3.2; ältere 0664-Dateien zieht ihr Besitzer bei der nächsten Nutzung nach). Nie für alle beschreibbar: Seit 4.3.3 lehnen Aufgaben mit Sperre ein für alle beschreibbares Verzeichnis ab (`lock_dir_insecure`, `php CMS/cli.php check` meldet es als blockiert); gehört es dem PHP-Benutzer und hat kein Sticky-Bit, wird es bei der ersten Nutzung auf 0775 (2775) gesetzt. Symbolische Links, harte Links und Nicht-Dateien an der Stelle einer Sperrdatei werden abgelehnt. `php CMS/cli.php check` warnt, wenn das Verzeichnis auf NFS/SMB liegt oder Rechte bzw. Gruppe nicht passen |
| `CMS_LOCK_ALLOW_WORLD_WRITABLE` | optional, seit 4.3.3: `true` erlaubt wieder ein für alle beschreibbares Sperrverzeichnis (Verhalten bis 4.3.2, `check` warnt dann nur). Nur als Übergang, bis die Rechte mit `chmod o-w` korrigiert sind |
| `CMS_SCHEMA_BOOTSTRAP_LOCK` | optional, seit 4.3.3: `false` lässt die automatische Migration beim ersten Request nach einem Update ohne die Sperre `schema` laufen (Verhalten bis 4.3.2). Standard: Sie läuft unter der Sperre und wird übersprungen, solange ein Datenbank-Update oder eine Wiederherstellung sie hält. Reparatur und Diagnose-Aktionen sperren immer |
| `CMS_PAYMENT_WEBHOOK_SLOTS` | optional, seit 4.3.4: wie viele Mollie-Webhooks gleichzeitig verarbeitet werden (ganze Zahl 0 bis 32, Standard `4`, `0` = ohne Begrenzung). Weitere Aufrufe bekommen `503` mit `Retry-After: 60` und werden von Mollie wiederholt; nutzt Sperrdateien im Sperrverzeichnis, siehe [admin/subscription/PAYMENTS.md](admin/subscription/PAYMENTS.md) |
| `CMS_MAX_IMAGE_PIXELS` | optional, seit 4.2.6: höchste Pixelzahl (Breite × Höhe) für Rasterbilder vor dem Dekodieren; Standard `50000000` (50 Megapixel), Minimum `1000000`. Größere Uploads werden abgelehnt (`image_too_large`) |
| `CMS_MEMBER_UPLOAD_QUOTA_MB` | optional, seit 4.2.6: Speicherkontingent je Mitglied für Uploads unter `member/user-<id>/` (seit 4.3.6 zusammen mit Editor.js-Bildern unter `editorjs/user-<id>/`) in MB; Standard `200`, `0` = kein Limit. Administratoren sind nicht begrenzt. Uploads über dem Kontingent werden abgelehnt (`upload.member_quota_exceeded`) |
| `CMS_PRIVATE_PATH` | seit 4.0.0: privater Speicher für geschützte Downloads, Formular-Uploads und Import-/Exportdateien (`PrivateStorageService`); absoluter Pfad, leer oder relativ → `CMS/private/`. Empfohlen: außerhalb des Webroots. Jeder Ordner erhält `.htaccess` (`Require all denied`) und eine leere `index.html` |
| `CMS_UPDATE_SIGNATURE_MODE` | seit 4.2.9, optional: Signaturprüfung der Core-Update-Pakete, `enforce` \| `warn` \| `off`; nicht gesetzt → `enforce`, sobald ein Vertrauensanker hinterlegt ist, sonst nur SHA-256 wie in 4.2.0. Seit 4.2.21 sind die Pakete unsigniert und es wird kein Anker ausgeliefert; es gilt die SHA-256-Prüfung. `warn`/`off` nur vorübergehend setzen, siehe [core/SECURITY.md](core/SECURITY.md) §8a |
| `CMS_UPDATE_TRUST_ANCHORS` | seit 4.2.9, optional: zusätzliche öffentliche Ed25519-Schlüssel für Core-Updates oder Widerruf ausgelieferter Schlüssel (Liste aus `key_id`, `public_key`, `valid_from`, `valid_until`, `revoked`), siehe [core/SECURITY.md](core/SECURITY.md) §8a |

Beispiel für einen Key:

```php
bin2hex(random_bytes(32))
```

Zeitzone im Template: `Europe/Berlin`; Vorrang hat die Zeitzone unter *Einstellungen → Allgemein*.

---

## File permissions | Dateirechte

**English**

Do not use `777` in production.

| Path | Recommendation |
|---|---|
| Directories | `755` |
| Normal files | `644` |
| `CMS/config.php` | `640` or `644` |
| `CMS/config/app.php` | `640` or `644` (web-inaccessible via `config/.htaccess`) |
| `CMS/config/` | writable by the server (`app.php`, `media-meta.json`, `media-settings.json`, `install.lock`); not publicly served |
| `CMS/private/` (or `CMS_PRIVATE_PATH`) | writable by the server; not publicly served. Not shipped: create it beforehand or let the server create it (the CMS folder must be writable once) |
| `CMS/logs/` | writable by the server only |
| `CMS/cache/` | writable by the server |
| `CMS/backups/` | not publicly served |
| `CMS/uploads/` | writable; execution of uploaded scripts must stay blocked |

**Deutsch**

Keine pauschalen `777`-Rechte in Produktion.

| Pfad | Empfehlung |
|---|---|
| Verzeichnisse | `755` |
| normale Dateien | `644` |
| `CMS/config.php` | `640` oder `644` |
| `CMS/config/app.php` | `640` oder `644` (per `config/.htaccess` nicht direkt auslieferbar) |
| `CMS/config/` | serverseitig beschreibbar (`app.php`, `media-meta.json`, `media-settings.json`, `install.lock`); nicht öffentlich auslieferbar |
| `CMS/private/` (bzw. `CMS_PRIVATE_PATH`) | serverseitig beschreibbar; nicht öffentlich auslieferbar. Wird nicht ausgeliefert: vorab anlegen oder vom Server anlegen lassen (der CMS-Ordner muss dafür einmalig beschreibbar sein) |
| `CMS/logs/` | nur serverseitig beschreibbar |
| `CMS/cache/` | serverseitig beschreibbar |
| `CMS/backups/` | nicht öffentlich auslieferbar |
| `CMS/uploads/` | beschreibbar; Ausführung hochgeladener Skripte muss blockiert bleiben |

---

## Web server | Webserver konfigurieren

Since 4.3.8 **Website-Zustand → Webserver & .htaccess** (`/admin/webserver`) checks and repairs the `.htaccess` files and prints these rules with your paths; see [admin/diagnose/WEBSERVER.md](admin/diagnose/WEBSERVER.md).

Seit 4.3.8 prüft und repariert **Website-Zustand → Webserver & .htaccess** (`/admin/webserver`) die `.htaccess`-Dateien und zeigt die Regeln mit den eigenen Pfaden an; siehe [admin/diagnose/WEBSERVER.md](admin/diagnose/WEBSERVER.md).

**English**

### Apache

Requirements:

- `mod_rewrite` enabled
- `AllowOverride All` for the web root
- directory indexes disabled

Shipped `CMS/.htaccess` does not use `<Directory>` blocks (invalid in `.htaccess`). Private runtime paths (`config/`, `core/`, `logs/`, `backups/`, `cache/`, `private/`) and installer internals are covered by rewrite / files rules. `php_value` limits apply only under `mod_php`; with PHP-FPM/CGI set upload limits in `php.ini`, the pool, or the hosting panel.

The private cache area stays blocked except public CSS/JS produced by `AssetOptimizerService` under `cache/optimized-assets/<hash>.min.css` and `cache/optimized-assets/<hash>.min.js`.

Public uploads remain direct URLs. `.htaccess` blocks executable uploads and hidden files, but allows normal files under `uploads/`. Exception: `uploads/member/` (private member files, delivered only through `/media-file` with an owner check) and `uploads/import/` (importer sources) are blocked. Local FontManager fonts under `uploads/fonts/` set WOFF/WOFF2/TTF/OTF MIME types so browsers load them with `X-Content-Type-Options: nosniff`.

Cross-origin loading: every response carries `Cross-Origin-Resource-Policy: same-site`. Public raster images under `uploads/` (PNG, JPEG, GIF, WebP, AVIF, ICO, BMP; not `uploads/member/`, not SVG) and the same images delivered inline via `/media-file` send `cross-origin`, so images in newsletters, webmail and the sandboxed mail preview in the admin load. HTML, SVG, PDF, scripts and all other files stay `same-site`.

PHP-FPM (`proxy_fcgi`): enable `mod_rewrite`, `mod_headers`, `mod_setenvif`, `mod_proxy_fcgi` (optional `mod_expires`, `mod_deflate`/`mod_brotli`) and hand `.php` files to the pool in the virtual host, for example:

```apache
<Directory /var/www/365cms/CMS>
    AllowOverride All
    Require all granted
</Directory>
<FilesMatch "\.php$">
    SetHandler "proxy:unix:/run/php/php8.4-fpm.sock|fcgi://localhost"
</FilesMatch>
ServerTokens Prod
ServerSignature Off
```

- The CMS sets the security headers per route (for example `X-Frame-Options: SAMEORIGIN` for the newsletter preview and the feed embed page, `Referrer-Policy: no-referrer` on pages with a token in the URL, a report-only CSP in debug mode). `.htaccess` only fills in missing values (`setifempty` on Apache, a separate section for static files on LiteSpeed). Do not add `Header always set` for `X-Frame-Options`, `Content-Security-Policy`, `Referrer-Policy` or `Cross-Origin-Resource-Policy` in the virtual host; it would replace these exceptions.
- Apache does not pass the `Authorization` header to PHP-FPM. The shipped `.htaccess` forwards it, so Bearer tokens of the REST API work; if `.htaccess` is not evaluated, use `CGIPassAuth On` in the `<Directory>` block.
- If PHP-FPM runs as a different user than Apache, Apache must still be able to read the files the CMS writes into `uploads/`. The CMS writes `uploads/.htaccess` and public media with mode `644`; with `640` Apache answers every upload with 403.
- `Header unset Server` in `.htaccess` cannot remove the server banner; `ServerTokens Prod` belongs in the server configuration.

### LiteSpeed and OpenLiteSpeed

LiteSpeed Enterprise (also used by hosters such as Hostinger) evaluates `.htaccess`, but not `Header setifempty`: up to 4.5.0 it sent a header named `setifempty` instead, and static files lacked `X-Frame-Options`, `Referrer-Policy`, CSP, HSTS and, outside `uploads/`, `Cross-Origin-Resource-Policy`. Since 4.5.1 `.htaccess` has separate sections for both servers.

- The core update replaces `.htaccess` in the CMS root. If your file differs from the new one, the old one stays as `.htaccess.bak-<version>` next to it; copy your own rules (for example `RewriteBase` or redirects) into the new file, do not put the old file back.
- If you deploy the files yourself and keep your own `.htaccess`, replace the section `# Security Headers` with the new one, or use *Website-Zustand → Webserver & .htaccess*: "Zurücksetzen" installs the shipped file, "Automatisch beheben" only removes the faulty header.
- Then clear the server and CDN cache; cached answers keep the old headers. Check with `curl -I https://example.com/assets/css/admin.css`: no `setifempty`, one `X-Frame-Options`. A second `Content-Security-Policy: upgrade-insecure-requests` is not from the CMS; the hoster or CDN adds it.
- OpenLiteSpeed only reads rewrite rules from `.htaccess`. Set the headers for static files in the WebAdmin (virtual host → *Context* → static context for `/assets/`, `/themes/`, `/plugins/`, `/uploads/` → *Header Operations*) with `set`, never for `/`, otherwise they replace the values of the CMS. The access rules for files that `.htaccess` blocks with `Require` or `FilesMatch` do not apply there either; use the live check under *Webserver & .htaccess*.

### Nginx

Unknown paths must reach `index.php`. The admin and member areas always go through the router, as `RewriteRule ^admin/` and `^member/` do in `.htaccess`; otherwise nginx runs `admin/index.php` directly for `/admin/` (empty page) and answers `/member/` with 403:

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}

location ~ ^/(?:admin|member)(?:/|$) {
    rewrite ^ /index.php last;
}
```

Do not serve `config/`, `logs/`, `cache/`, `backups/`, `private/` or `core/` as static files, nor the working directories of a file restore (`.365cms_restore_*`, up to 4.3.2 without the dot) or of a running update (`365cms_upd_stage_*`, `365cms_upd_backup_*` in `plugins/`, `themes/` and next to the CMS directory), nor the version manifest `update.json` of a Git checkout. Nginx ignores `.htaccess`, so the private paths must be mirrored explicitly:

```nginx
# Private runtime paths, bundled libraries and installer internals
location ~ "^/cache/optimized-assets/[a-f0-9]{24}\.min\.(?:css|js)$" { try_files $uri =404; }
location ~ ^/(?:config|core|logs|backups|cache|private|vendor)(?:/|$) { return 403; }
location ~* ^/(?:config\.php|cli\.php|update-recover\.php|composer\.(?:json|lock)|package(?:-lock)?\.json|phpunit\.xml(?:\.dist)?|README(?:\.md)?|Changelog(?:_old)?\.md)$ { return 403; }
location ~ ^/install/.+\.php$ { return 403; }
location ~ ^/\.?365cms_restore_ { return 403; }
location ~ /365cms_upd_(?:stage|backup)_ { return 403; }
location = /update.json { return 403; }
location ~ /\.(?!well-known/) { return 403; }
location ~ (?:\.(?:bak|old|orig|save|swp|swo|tmp|dist)|~)$ { return 403; }

# Private uploads (served only via /media-file) and importer sources/reports
location ~ ^/uploads/(?:member|import)(?:/|$) { return 403; }
location ~ ^/plugins/cms-importer/(?:reports|wp_import|wp_import_files)(?:/|$) { return 403; }

# Never execute scripts from uploads or asset folders; library metadata under assets/ stays private (as in .htaccess)
location ~* ^/(?:uploads|assets)/.*\.(?:php[0-9]?|phtml|phar)$ { return 403; }
location ~* ^/assets/.*\.(?:inc|ser|json|lock|md|dist|neon|ya?ml|xml|scss|sh)$ { return 403; }
```

Missing static files under `assets/`, `themes/`, `plugins/` and `uploads/` are answered by `.htaccess` with a plain 404 (since 3.5.0), so bot scans for old asset URLs no longer boot the CMS. Nginx equivalent (place after the blocking rules above):

```nginx
location ~* ^/(?:assets|themes|plugins)/.+\.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|mp4|webm|mp3|ogg|wav|pdf|zip)$ {
    try_files $uri =404;
    add_header X-Content-Type-Options "nosniff" always;
}

# Uploads: only existing files, no MIME sniffing, no scripts (headers of .htaccess / uploads/.htaccess)
location ~ ^/uploads/ {
    try_files $uri =404;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" always;
}
```

Nginx evaluates regex locations in order: keep these rules above your `location ~ \.php$` FastCGI handler and the `cache/optimized-assets` rule before the generic private-path rule. A regular expression containing `{` or `}` must be quoted, otherwise `nginx -t` rejects the configuration. Static files get no security headers from 365CMS (only PHP responses do), so the upload location sets `nosniff` and a Content Security Policy without scripts itself. On Apache, `.htaccess` sets the same policy for static files under `uploads/` since 4.3.6 (up to 4.3.5 they only got the general fallback policy with `script-src 'self'`). Like the general fallback, it is not added when the response already carries `Content-Security-Policy-Report-Only` (core responses in debug mode, for example the 404 page for a missing file under `uploads/`). With `try_files $uri =404` nginx answers missing uploads itself, so no core response passes through these locations.

Compression and browser caching: on Apache, `.htaccess` enables Brotli/Deflate and sets `Cache-Control`/`Expires`. Nginx ignores both, and stock Nginx compresses only `text/html` and sends no `Cache-Control` for static files. Without the following rules `style.css` is sent as about 97 KB instead of about 17 KB, and every page view revalidates each asset. Put the compression directives in the `server` (or `http`) block and use the two cache locations in place of the `assets|themes|plugins` location above; the uploads cache location goes before the general `^/uploads/` location:

```nginx
gzip on;
gzip_vary on;
gzip_comp_level 5;
gzip_min_length 1024;
gzip_types text/css application/javascript text/javascript application/json image/svg+xml application/xml text/xml text/plain font/ttf font/otf;
# With ngx_brotli installed:
# brotli on;
# brotli_types text/css application/javascript text/javascript application/json image/svg+xml application/xml text/xml text/plain font/ttf font/otf;

# Theme, plugin and core assets carry ?v=<version>: cache for a year.
location ~* ^/(?:assets|themes|plugins)/.+\.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot)$ {
    try_files $uri =404;
    expires 1y;
    add_header Cache-Control "public, max-age=31536000, immutable" always;
    add_header X-Content-Type-Options "nosniff" always;
}

# Uploads keep their URL when a file is replaced: short lifetime, never immutable.
# Public raster images may be loaded by other sites (newsletters, webmail): CORP cross-origin.
location ~* ^/uploads/.+\.(?:png|jpe?g|gif|webp|avif|ico|bmp)$ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=86400, stale-while-revalidate=604800" always;
    add_header Cross-Origin-Resource-Policy "cross-origin" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" always;
}
# Self-hosted FontManager fonts: usable from other origins, as in .htaccess.
location ~* ^/uploads/fonts/.+\.(?:css|woff2?|ttf|otf)$ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=86400, stale-while-revalidate=604800" always;
    add_header Access-Control-Allow-Origin "*" always;
    add_header Cross-Origin-Resource-Policy "cross-origin" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" always;
}
# All other uploads (SVG, PDF, media, archives, CSS/JS): same site only.
location ~* ^/uploads/.+\.(?:svg|woff2?|ttf|otf|eot|mp4|webm|mp3|ogg|wav|pdf|zip|css|js)$ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=86400, stale-while-revalidate=604800" always;
    add_header Cross-Origin-Resource-Policy "same-site" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" always;
}
```

`add_header` inside a location replaces all `add_header` directives inherited from the `server` block. If you set security headers there, repeat them in these locations. The hashed files under `cache/optimized-assets/` may also get `expires 1y;` in their own location.

Admin assets (since 4.3.6): the admin and the editor load the minified files `*.min.css`/`*.min.js` that ship next to their sources in `CMS/assets/css/` and `CMS/assets/js/` (about a third smaller before compression); no build step is needed on the server. `cms_asset_url()` appends `?v=<file time>`, so the rules above may cache `/assets/` for a year (`immutable`) and an update still reaches every browser at once. Keep Brotli or Gzip on for `text/css` and `application/javascript`: together with minification `editor-init.js` goes over the wire at roughly 40 KB (gzip) instead of 255 KB. The admin header loads `tabler-icons/tabler-icons.admin.css` (about 42 KB instead of 331 KB) with only the icon classes named in the code; pages with an icon picker, plugin pages and sidebar entries with an icon outside that subset load the full `tabler-icons.min.css`, and `js/admin-icons.js` loads it as a fallback as soon as an icon without glyph appears. If you edit a source file on the server, the source is served until its `.min` file is regenerated; with `CMS_DEBUG` or `CMS_ASSETS_MINIFIED = false` the sources and the full icon file are always served. To regenerate the `.min` files and the icon subset after editing sources, run `CMS\Services\AdminAssetMinifier::writeAll()` from the installation directory (`CMS/`), for example:

```bash
php -r "define('ABSPATH', getcwd() . '/'); require 'core/autoload.php'; CMS\Services\AdminAssetMinifier::writeAll(ABSPATH . 'assets/');"
```

**Deutsch**

### Apache

Voraussetzungen:

- `mod_rewrite` aktiv
- `AllowOverride All` für das Webroot
- Verzeichnisindexe deaktiviert

Die ausgelieferte `CMS/.htaccess` nutzt keine `<Directory>`-Blöcke (im `.htaccess`-Kontext unzulässig). Private Runtime-Pfade (`config/`, `core/`, `logs/`, `backups/`, `cache/`, `private/`) und Installer-Interna werden über Rewrite-/Files-Regeln geschützt. `php_value`-Limits gelten nur unter `mod_php`; bei PHP-FPM/CGI müssen Upload-Limits in `php.ini`, Pool-Config oder Hosting-Panel gesetzt werden.

Der private Cache bleibt gesperrt, ausgenommen öffentliche CSS-/JS-Dateien von `AssetOptimizerService` unter `cache/optimized-assets/<hash>.min.css` und `cache/optimized-assets/<hash>.min.js`.

Öffentliche Uploads bleiben direkte URLs. Die `.htaccess` blockiert ausführbare Uploads und versteckte Dateien, lässt normale Dateien unter `uploads/` aber durch. Ausnahme: `uploads/member/` (private Mitglieder-Dateien, nur über `/media-file` mit Besitzerprüfung) und `uploads/import/` (Importer-Quellen) sind gesperrt. Für lokale FontManager-Schriften unter `uploads/fonts/` werden WOFF/WOFF2/TTF/OTF-MIME-Typen gesetzt, damit Browser sie auch mit `X-Content-Type-Options: nosniff` laden.

Laden von fremden Websites: Jede Antwort trägt `Cross-Origin-Resource-Policy: same-site`. Öffentliche Rasterbilder unter `uploads/` (PNG, JPEG, GIF, WebP, AVIF, ICO, BMP; nicht `uploads/member/`, keine SVG) und dieselben Bilder über `/media-file` mit `disposition=inline` senden `cross-origin`, damit Bilder in Newslettern, im Webmail und in der sandboxed Mail-Vorschau des Admins laden. HTML, SVG, PDF, Skripte und alle übrigen Dateien bleiben `same-site`.

PHP-FPM (`proxy_fcgi`): `mod_rewrite`, `mod_headers`, `mod_setenvif` und `mod_proxy_fcgi` aktivieren (optional `mod_expires`, `mod_deflate`/`mod_brotli`) und `.php`-Dateien im VirtualHost an den Pool übergeben, zum Beispiel:

```apache
<Directory /var/www/365cms/CMS>
    AllowOverride All
    Require all granted
</Directory>
<FilesMatch "\.php$">
    SetHandler "proxy:unix:/run/php/php8.4-fpm.sock|fcgi://localhost"
</FilesMatch>
ServerTokens Prod
ServerSignature Off
```

- Das CMS setzt die Sicherheits-Header je Route (zum Beispiel `X-Frame-Options: SAMEORIGIN` für die Newsletter-Vorschau und die Einbettungsseite des Feed-Aggregators, `Referrer-Policy: no-referrer` auf Seiten mit Token in der URL, im Debug-Modus eine CSP nur als Report-Only). Die `.htaccess` ergänzt nur fehlende Werte (unter Apache mit `setifempty`, unter LiteSpeed in einem eigenen Abschnitt für statische Dateien). Im VirtualHost deshalb kein `Header always set` für `X-Frame-Options`, `Content-Security-Policy`, `Referrer-Policy` oder `Cross-Origin-Resource-Policy` ergänzen, weil es diese Ausnahmen ersetzt.
- Apache reicht den `Authorization`-Kopf nicht an PHP-FPM weiter. Die ausgelieferte `.htaccess` übernimmt das, damit Bearer-Token der REST-API ankommen; wird die `.htaccess` nicht ausgewertet, `CGIPassAuth On` im `<Directory>`-Block setzen.
- Läuft PHP-FPM unter einem anderen Benutzer als Apache, muss Apache die Dateien lesen können, die das CMS in `uploads/` schreibt. Das CMS schreibt `uploads/.htaccess` und öffentliche Medien mit `644`; bei `640` beantwortet Apache jeden Upload mit 403.
- `Header unset Server` in der `.htaccess` entfernt die Serverkennung nicht; `ServerTokens Prod` gehört in die Serverkonfiguration.

### LiteSpeed und OpenLiteSpeed

LiteSpeed Enterprise (auch bei Hostern wie Hostinger) wertet die `.htaccess` aus, kennt aber `Header setifempty` nicht: Bis 4.5.0 sendete der Server stattdessen eine Kopfzeile namens `setifempty`, und statischen Dateien fehlten `X-Frame-Options`, `Referrer-Policy`, CSP, HSTS und außerhalb von `uploads/` auch `Cross-Origin-Resource-Policy`. Seit 4.5.1 hat die `.htaccess` getrennte Abschnitte für beide Server.

- Das Core-Update ersetzt die `.htaccess` im CMS-Hauptordner. Weicht deine Datei von der neuen ab, bleibt die alte als `.htaccess.bak-<Version>` daneben liegen; übernimm eigene Regeln (etwa `RewriteBase` oder Weiterleitungen) in die neue Datei und spiele die alte nicht zurück.
- Spielst du die Dateien selbst ein und behältst deine `.htaccess`, ersetze den Abschnitt `# Security Headers` durch den neuen oder nutze *Website-Zustand → Webserver & .htaccess*: „Zurücksetzen“ spielt die mitgelieferte Datei ein, „Automatisch beheben“ entfernt nur die falsche Kopfzeile.
- Danach den Cache von Server und CDN leeren; zwischengespeicherte Antworten behalten die alten Kopfzeilen. Prüfen mit `curl -I https://example.com/assets/css/admin.css`: kein `setifempty`, ein `X-Frame-Options`. Eine zweite Zeile `Content-Security-Policy: upgrade-insecure-requests` stammt nicht vom CMS, sondern von Hoster oder CDN.
- OpenLiteSpeed liest aus der `.htaccess` nur Rewrite-Regeln. Kopfzeilen für statische Dateien gehören dort in den WebAdmin (virtueller Host → *Context* → statischer Kontext für `/assets/`, `/themes/`, `/plugins/`, `/uploads/` → *Header Operations*), jeweils mit `set` und nie für `/`, sonst ersetzen sie die Werte des CMS. Auch Sperren mit `Require` oder `FilesMatch` gelten dort nicht; die Live-Prüfung unter *Webserver & .htaccess* zeigt offene Ordner.

### Nginx

Unbekannte Pfade müssen bei `index.php` landen. Admin- und Mitgliederbereich laufen immer über den Router, wie `RewriteRule ^admin/` und `^member/` in der `.htaccess`; sonst führt nginx für `/admin/` direkt `admin/index.php` aus (leere Seite) und beantwortet `/member/` mit 403:

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}

location ~ ^/(?:admin|member)(?:/|$) {
    rewrite ^ /index.php last;
}
```

`config/`, `logs/`, `cache/`, `backups/`, `private/` und `core/` nicht als statische Dateien ausliefern, ebenso wenig die Arbeitsverzeichnisse einer Datei-Wiederherstellung (`.365cms_restore_*`, bis 4.3.2 ohne Punkt) und eines laufenden Updates (`365cms_upd_stage_*`, `365cms_upd_backup_*` in `plugins/`, `themes/` und neben dem CMS-Verzeichnis) sowie das Versionsmanifest `update.json` eines Git-Checkouts. Nginx wertet keine `.htaccess` aus, deshalb müssen die privaten Pfade ausdrücklich nachgebildet werden:

```nginx
# Private Runtime-Pfade, gebündelte Libraries und Installer-Interna
location ~ "^/cache/optimized-assets/[a-f0-9]{24}\.min\.(?:css|js)$" { try_files $uri =404; }
location ~ ^/(?:config|core|logs|backups|cache|private|vendor)(?:/|$) { return 403; }
location ~* ^/(?:config\.php|cli\.php|update-recover\.php|composer\.(?:json|lock)|package(?:-lock)?\.json|phpunit\.xml(?:\.dist)?|README(?:\.md)?|Changelog(?:_old)?\.md)$ { return 403; }
location ~ ^/install/.+\.php$ { return 403; }
location ~ ^/\.?365cms_restore_ { return 403; }
location ~ /365cms_upd_(?:stage|backup)_ { return 403; }
location = /update.json { return 403; }
location ~ /\.(?!well-known/) { return 403; }
location ~ (?:\.(?:bak|old|orig|save|swp|swo|tmp|dist)|~)$ { return 403; }

# Private Uploads (nur über /media-file) sowie Importer-Quellen/-Berichte
location ~ ^/uploads/(?:member|import)(?:/|$) { return 403; }
location ~ ^/plugins/cms-importer/(?:reports|wp_import|wp_import_files)(?:/|$) { return 403; }

# Skripte aus uploads/ und assets/ nie ausführen; Paket-Metadaten der Libraries unter assets/ nicht ausliefern (wie .htaccess)
location ~* ^/(?:uploads|assets)/.*\.(?:php[0-9]?|phtml|phar)$ { return 403; }
location ~* ^/assets/.*\.(?:inc|ser|json|lock|md|dist|neon|ya?ml|xml|scss|sh)$ { return 403; }
```

Fehlende statische Dateien unter `assets/`, `themes/`, `plugins/` und `uploads/` beantwortet die `.htaccess` seit 3.5.0 direkt mit einer schlanken 404, damit Bot-Scans nach alten Asset-URLs nicht jedes Mal das CMS starten. Nginx-Gegenstück (nach den Sperrregeln oben einfügen):

```nginx
location ~* ^/(?:assets|themes|plugins)/.+\.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|mp4|webm|mp3|ogg|wav|pdf|zip)$ {
    try_files $uri =404;
    add_header X-Content-Type-Options "nosniff" always;
}

# Uploads: nur vorhandene Dateien, kein MIME-Sniffing, keine Skripte (Header wie .htaccess bzw. uploads/.htaccess)
location ~ ^/uploads/ {
    try_files $uri =404;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" always;
}
```

Nginx prüft Regex-Locations in Reihenfolge: Diese Regeln über dem `location ~ \.php$`-FastCGI-Handler platzieren und die `cache/optimized-assets`-Regel vor der allgemeinen Sperrregel. Reguläre Ausdrücke mit `{` oder `}` müssen in Anführungszeichen stehen, sonst lehnt `nginx -t` die Konfiguration ab. Statische Dateien erhalten keine Sicherheits-Header vom CMS (nur PHP-Antworten), deshalb setzt die Upload-Location `nosniff` und eine Content Security Policy ohne Skripte selbst. Unter Apache setzt die `.htaccess` seit 4.3.6 dieselbe Policy für statische Dateien unter `uploads/` (bis 4.3.5 galt dort nur die allgemeine Fallback-Policy mit `script-src 'self'`).

Komprimierung und Browser-Cache: Unter Apache aktiviert die `.htaccess` Brotli/Deflate und setzt `Cache-Control`/`Expires`. Nginx wertet beides nicht aus, und ein Standard-Nginx komprimiert nur `text/html` und sendet für statische Dateien kein `Cache-Control`. Ohne die folgenden Regeln geht `style.css` mit rund 97 KB statt rund 17 KB über die Leitung, und jeder Seitenaufruf prüft jedes Asset erneut. Die Komprimierung gehört in den `server`- (oder `http`-)Block, die beiden Cache-Locations ersetzen die `assets|themes|plugins`-Location oben; die Upload-Cache-Location steht vor der allgemeinen `^/uploads/`-Location:

```nginx
gzip on;
gzip_vary on;
gzip_comp_level 5;
gzip_min_length 1024;
gzip_types text/css application/javascript text/javascript application/json image/svg+xml application/xml text/xml text/plain font/ttf font/otf;
# Mit installiertem ngx_brotli:
# brotli on;
# brotli_types text/css application/javascript text/javascript application/json image/svg+xml application/xml text/xml text/plain font/ttf font/otf;

# Theme-, Plugin- und Core-Assets tragen ?v=<Version>: ein Jahr cachen.
location ~* ^/(?:assets|themes|plugins)/.+\.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot)$ {
    try_files $uri =404;
    expires 1y;
    add_header Cache-Control "public, max-age=31536000, immutable" always;
    add_header X-Content-Type-Options "nosniff" always;
}

# Uploads behalten beim Ersetzen ihre URL: kurze Laufzeit, nie immutable.
# Öffentliche Rasterbilder dürfen fremde Websites laden (Newsletter, Webmail): CORP cross-origin.
location ~* ^/uploads/.+\.(?:png|jpe?g|gif|webp|avif|ico|bmp)$ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=86400, stale-while-revalidate=604800" always;
    add_header Cross-Origin-Resource-Policy "cross-origin" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" always;
}
# Selbst gehostete Schriften des FontManagers: wie in der .htaccess von fremden Herkünften nutzbar.
location ~* ^/uploads/fonts/.+\.(?:css|woff2?|ttf|otf)$ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=86400, stale-while-revalidate=604800" always;
    add_header Access-Control-Allow-Origin "*" always;
    add_header Cross-Origin-Resource-Policy "cross-origin" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" always;
}
# Alle übrigen Uploads (SVG, PDF, Medien, Archive, CSS/JS): nur dieselbe Site.
location ~* ^/uploads/.+\.(?:svg|woff2?|ttf|otf|eot|mp4|webm|mp3|ogg|wav|pdf|zip|css|js)$ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=86400, stale-while-revalidate=604800" always;
    add_header Cross-Origin-Resource-Policy "same-site" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" always;
}
```

`add_header` in einer Location ersetzt alle aus dem `server`-Block geerbten `add_header`-Anweisungen. Wer dort Sicherheits-Header setzt, muss sie in diesen Locations wiederholen. Die Hash-Dateien unter `cache/optimized-assets/` dürfen in ihrer eigenen Location zusätzlich `expires 1y;` erhalten.

Admin-Assets (seit 4.3.6): Admin und Editor laden die minifizierten Dateien `*.min.css`/`*.min.js`, die neben ihren Quellen in `CMS/assets/css/` und `CMS/assets/js/` mitgeliefert werden (vor der Kompression rund ein Drittel kleiner); auf dem Server ist kein Build-Schritt nötig. `cms_asset_url()` hängt `?v=<Dateizeit>` an, deshalb dürfen die Regeln oben `/assets/` ein Jahr lang cachen (`immutable`), und ein Update erreicht trotzdem jeden Browser sofort. Brotli oder Gzip für `text/css` und `application/javascript` bleiben eingeschaltet: Zusammen mit der Minifizierung geht `editor-init.js` mit rund 40 KB (gzip) statt 255 KB über die Leitung. Der Admin-Kopf lädt `tabler-icons/tabler-icons.admin.css` (rund 42 KB statt 331 KB) mit den Icon-Klassen, die der Code nennt; Seiten mit Symbolauswahl, Plugin-Seiten und Einträge der Seitenleiste mit einem Symbol außerhalb dieser Teilmenge laden die vollständige `tabler-icons.min.css`, und `js/admin-icons.js` lädt sie als Rückfall nach, sobald ein Symbol ohne Glyphe erscheint. Wer eine Quelldatei auf dem Server ändert, bekommt die Quelle ausgeliefert, bis die `.min`-Datei neu erzeugt ist; mit `CMS_DEBUG` oder `CMS_ASSETS_MINIFIED = false` immer die Quellen und die vollständige Icon-Datei. Neu erzeugt werden die `.min`-Dateien und die Icon-Teilmenge nach einer Änderung an den Quellen mit `CMS\Services\AdminAssetMinifier::writeAll()`, aufgerufen im Installationsverzeichnis (`CMS/`), zum Beispiel:

```bash
php -r "define('ABSPATH', getcwd() . '/'); require 'core/autoload.php'; CMS\Services\AdminAssetMinifier::writeAll(ABSPATH . 'assets/');"
```

---

## First start | Erster Start

**English**

After configuration:

1. Open the production `SITE_URL`
2. 365CMS loads `CMS/config.php`
3. The stub loads `CMS/config/app.php`
4. `CMS\Bootstrap` detects mode (`web` / `admin` / `api` / `cli`) and initializes services and routing
5. `CMS\Database` and `CMS\SchemaManager` create the base schema (`v36` since 4.6.0) if needed
6. If you used the installer, the first admin account is created in the installer (step 5 of 6)

Change the first admin password immediately after install.

Since 4.3.4 step 5 holds the operations lock `schema` (`cache/locks/schema.lock`) from writing `CMS/config/app.php` until the tables and the administrator exist. A request arriving in that window (bot, monitoring) skips table creation and does not create an additional `admin` account. A second installer run at the same time (other tab) stops with "Die Installation läuft bereits". If the lock file cannot be created, the installer continues without the lock as before and writes a warning to the PHP error log.

Without the installer, the first request on an empty database creates the account `admin` with a random password and writes it to `CMS/logs/admin-credentials.txt` (mode 0600 from the start). Since 4.3.4 the file is only written when this account was actually created; if an account named `admin` (or with `ADMIN_EMAIL`) already exists without the role `admin`, the log says "Default admin not created" and no file appears.

**Deutsch**

Nach korrekter Konfiguration:

1. Browser auf die produktive `SITE_URL` öffnen
2. 365CMS lädt `CMS/config.php`
3. Der Stub lädt `CMS/config/app.php`
4. `CMS\Bootstrap` erkennt den Modus (`web` / `admin` / `api` / `cli`) und initialisiert Services und Routing
5. `CMS\Database` und `CMS\SchemaManager` legen bei Bedarf das Basisschema (`v36` seit 4.6.0) an
6. Beim Installer wird das erste Admin-Konto im Installer angelegt (Schritt 5 von 6)

Das erste Admin-Passwort nach der Installation sofort ändern.

Seit 4.3.4 hält Schritt 5 die Betriebssperre `schema` (`cache/locks/schema.lock`) vom Schreiben der `CMS/config/app.php` bis Tabellen und Administrator angelegt sind. Ein Request in diesem Zeitfenster (Bot, Monitoring) überspringt die Tabellenanlage und legt kein zusätzliches Konto `admin` an. Ein zweiter gleichzeitiger Installer-Lauf (anderer Tab) bricht mit „Die Installation läuft bereits“ ab. Ist die Sperrdatei nicht anlegbar, installiert der Installer wie bisher ohne Sperre und schreibt eine Warnung ins PHP-Fehlerprotokoll.

Ohne Installer legt der erste Request auf einer leeren Datenbank das Konto `admin` mit Zufallspasswort an und schreibt es nach `CMS/logs/admin-credentials.txt` (von Anfang an Rechte 0600). Seit 4.3.4 entsteht die Datei nur, wenn dieses Konto tatsächlich angelegt wurde; gibt es schon ein Konto `admin` (oder eines mit `ADMIN_EMAIL`) ohne die Rolle `admin`, steht im Protokoll „Default admin not created“, und es entsteht keine Datei.

---

## Cron and console | Cron und Konsole

**English**

Scheduled work runs through `CMS/cron.php`; run it as the web server user so that files it creates stay writable for PHP. Since 4.3.6 a run as root (including a mail-queue-only run while another cron run holds the lock) writes a warning to the log channel `cron`, `status` and `check` (row `cron_user`) report it and the alert `cron.as_root` is raised until the next run as another user; since 4.4.0 `cron.php` refuses to run as root on the console (no tasks run, the admin area shows a failed cron run) unless `config/app.php` contains `define('CMS_CRON_ALLOW_ROOT', true);`, for example in containers where PHP itself runs as root. The admin pages *Cron status* and *Mail settings* show the commands with `sudo -u <web server user>`. A typical crontab (`crontab -u www-data -e`):

```cron
# mail queue every minute (also starts due hourly and daily runs)
* * * * * php /var/www/365cms/CMS/cron.php --task=mail-queue --quiet
# all due tasks every five minutes
*/5 * * * * php /var/www/365cms/CMS/cron.php --task=all --quiet
```

Since 4.3.0 `php CMS/cli.php cron:run` does the same run; existing lines with `cron.php` keep working. Runs share locks with the admin, so a second run ends with exit code 75 instead of running twice. The console `CMS/cli.php` (help: `php CMS/cli.php help`) also offers status checks for monitoring agents (`status --exit-on=warning`, `check --exit-on=error`), the database update (`schema:update --backup`), backups and emergency access. It refuses to run as root unless `--allow-root` is given; start it with `sudo -u www-data`. The root check needs the PHP extension `posix` (recommended); without it the console refuses to run unless `--allow-root` is given (since 4.3.2). Use the CLI binary (`php`, e.g. `/usr/bin/php8.4`), not `php-cgi`: since 4.3.2 `cli.php` reports a wrong binary on STDERR with exit code 1. `cron.php` under `php-cgi` does not show this message, so check the crontab binary. `php CMS/update.php` checks, like `schema:update`, the update lock, since 4.3.3 also the root check (exit 4, `--allow-root`) and the `schema` preflight (exit 3); run it as `sudo -u www-data` as well. Web servers must not serve `cli.php`: `.htaccess` blocks it, and the nginx example above contains the same rule. The same applies to `update-recover.php` (since 4.3.4): if a core update dies in the middle of the file swap, the site answers 503 "Update unterbrochen" and the console exits with 75 until `sudo -u www-data php CMS/update-recover.php --rollback` (or `--forward`) resolves it ([admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md#abbruch-und-wiederherstellung)). Details: [core/CLI.md](core/CLI.md).

**Deutsch**

Geplante Aufgaben laufen über `CMS/cron.php`; als Benutzer des Webservers starten, damit angelegte Dateien für PHP beschreibbar bleiben. Seit 4.3.6 schreibt ein Lauf als root (auch ein Lauf, der bei belegter Sperre nur die Mail-Queue verarbeitet) eine Warnung in den Log-Kanal `cron`, `status` und `check` (Zeile `cron_user`) melden ihn, und der Alarm `cron.as_root` bleibt offen, bis der Cron wieder als anderer Benutzer läuft. Seit 4.4.0 weist `cron.php` den Aufruf als root auf der Konsole ab (es laufen keine Aufgaben, der Admin zeigt einen gescheiterten Cron-Lauf), außer in `config/app.php` steht `define('CMS_CRON_ALLOW_ROOT', true);`, zum Beispiel in Containern, in denen auch PHP als root läuft. Die Admin-Seiten *Cron-Status* und *Mail-Einstellungen* zeigen die Befehle mit `sudo -u <Webserver-Benutzer>`. Eine übliche Crontab (`crontab -u www-data -e`):

```cron
# Mail-Warteschlange jede Minute (stößt auch fällige Hourly- und Daily-Läufe an)
* * * * * php /var/www/365cms/CMS/cron.php --task=mail-queue --quiet
# alle fälligen Aufgaben alle fünf Minuten
*/5 * * * * php /var/www/365cms/CMS/cron.php --task=all --quiet
```

Seit 4.3.0 führt `php CMS/cli.php cron:run` denselben Lauf aus; bestehende Zeilen mit `cron.php` laufen unverändert. Läufe teilen sich die Sperren mit dem Admin: Ein zweiter gleichzeitiger Lauf endet mit Exitcode 75, statt doppelt zu arbeiten. Die Konsole `CMS/cli.php` (Hilfe: `php CMS/cli.php help`) bietet außerdem Statusprüfungen für Monitoring-Agenten (`status --exit-on=warning`, `check --exit-on=error`), das Datenbank-Update (`schema:update --backup`), Sicherungen und Notfallzugänge. Als root startet sie nur mit `--allow-root`; deshalb mit `sudo -u www-data` aufrufen. Die root-Sperre braucht die PHP-Erweiterung `posix` (empfohlen); ohne sie startet die Konsole seit 4.3.2 nur mit `--allow-root`. Das CLI-Binary verwenden (`php`, z. B. `/usr/bin/php8.4`), nicht `php-cgi`: `cli.php` meldet ein falsches Binary seit 4.3.2 auf STDERR mit Exitcode 1. `cron.php` unter `php-cgi` zeigt diese Meldung nicht, deshalb das Binary in der Crontab prüfen. `php CMS/update.php` prüft wie `schema:update` die Update-Sperre, seit 4.3.3 auch die root-Sperre (Exit 4, `--allow-root`) und die Vorprüfung `schema` (Exit 3); ebenfalls mit `sudo -u www-data` starten. Webserver dürfen `cli.php` nicht ausliefern: `.htaccess` sperrt sie, das nginx-Beispiel oben enthält dieselbe Regel. Dasselbe gilt seit 4.3.4 für `update-recover.php`: Bricht ein Core-Update mitten im Tausch der Dateien ab, antwortet die Website mit 503 „Update unterbrochen“ und die Konsole mit Exit-Code 75, bis `sudo -u www-data php CMS/update-recover.php --rollback` (oder `--forward`) den Stand auflöst ([admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md#abbruch-und-wiederherstellung)). Details: [core/CLI.md](core/CLI.md).

---

## Production checklist | Produktions-Checkliste

**English**

- [ ] All placeholders in `CMS/config/app.php` replaced
- [ ] Strong `AUTH_KEY` / `SECURE_AUTH_KEY` / `NONCE_KEY` / `CMS_ENCRYPTION_KEY`; copy of `config/app.php` stored apart from the backups
- [ ] `CMS_DEBUG` is `false`
- [ ] HTTPS active
- [ ] `SITE_URL` has no trailing slash and no subdirectory
- [ ] `config/`, `logs/`, `cache/`, `backups/`, `core/`, `private/`, `vendor/` not publicly readable
- [ ] First admin password changed (minimum 12 characters at install time)
- [ ] `install.php` removed or locked down
- [ ] Backups scheduled; `CMS_BACKUP_PATH` outside the web root or backup encryption enabled
- [ ] Write access limited to `config/`, `logs/`, `cache/`, `uploads/`, `backups/` (or the `CMS_BACKUP_PATH` directory) and `private/` (or the `CMS_PRIVATE_PATH` directory)
- [ ] Cron runs as the web server user (at least the mail queue every minute); `cli.php` not reachable over HTTP (expect 403 or 404)
- [ ] Alert recipients set under *Website-Zustand → Alarme* and a test alert sent (`php CMS/cli.php alerts:test --channel=mail`)
- [ ] If used: offsite backups configured (*Backup settings*, S3-compatible target; only `CMSENC2`-encrypted backups are copied, so enable backup encryption first) and the cron runs at least hourly (offsite retries, webhook delivery, content expiry)
- [ ] Update from 4.0.0 to 4.1.0 on a marketplace host: back up `CMS/marketplace/` first, because the 4.0.0 updater still moves it into the rollback directory; from 4.1.0 on, core updates leave `marketplace/` untouched

**Deutsch**

- [ ] Platzhalter in `CMS/config/app.php` vollständig ersetzt
- [ ] starke `AUTH_KEY` / `SECURE_AUTH_KEY` / `NONCE_KEY` / `CMS_ENCRYPTION_KEY`; Kopie von `config/app.php` getrennt von den Backups aufbewahrt
- [ ] `CMS_DEBUG` ist `false`
- [ ] HTTPS aktiv
- [ ] `SITE_URL` ohne Trailing Slash und ohne Unterverzeichnis
- [ ] `config/`, `logs/`, `cache/`, `backups/`, `core/`, `private/`, `vendor/` nicht öffentlich lesbar
- [ ] erstes Admin-Passwort geändert (Installer: mindestens 12 Zeichen)
- [ ] `install.php` entfernt oder abgesichert
- [ ] regelmäßige Backups eingerichtet; `CMS_BACKUP_PATH` außerhalb des Webroots oder Backup-Verschlüsselung aktiv
- [ ] Schreibrechte auf `config/`, `logs/`, `cache/`, `uploads/`, `backups/` (bzw. das Verzeichnis aus `CMS_BACKUP_PATH`) und `private/` (bzw. das Verzeichnis aus `CMS_PRIVATE_PATH`) begrenzt
- [ ] Cron läuft als Benutzer des Webservers (mindestens die Mail-Warteschlange jede Minute); `cli.php` per HTTP nicht erreichbar (erwartet 403 oder 404)
- [ ] Alarm-Empfänger unter *Website-Zustand → Alarme* eingetragen und ein Testalarm verschickt (`php CMS/cli.php alerts:test --channel=mail`)
- [ ] Falls genutzt: Offsite-Backups eingerichtet (*Backup-Einstellungen*, S3-kompatibles Ziel; kopiert werden nur mit `CMSENC2` verschlüsselte Backups. Backup-Verschlüsselung also zuerst einschalten) und der Cron läuft mindestens stündlich (Offsite-Wiederholungen, Webhook-Zustellung, Ablauf von Inhalten)
- [ ] Update von 4.0.0 auf 4.1.0 auf einem Marketplace-Host: `CMS/marketplace/` vorher sichern, weil der Updater von 4.0.0 das Verzeichnis noch ins Rollback-Verzeichnis schiebt; ab 4.1.0 bleibt `marketplace/` bei Core-Updates unangetastet

---

## Updates | Aktualisieren

**English**

Core updates run in the admin under `/admin/updates` (capability `manage_settings`). The page reads the update manifest `update.json` from `core_update_url` (default `https://365cms.de/marketplace/core/365cms/update.json`, GitHub repository as fallback). The manifest names `version`, `min_php`, `schema_version`, `download_url` and `checksum_sha256`; without a valid SHA-256 checksum only the manual installation is offered.

Since 4.3.4 the packages of the current release are in `RELEASE/PUBLIC/core/365cms/` (the content of `https://365cms.de/marketplace/core/365cms/`): `365CMS-<version>-update.zip` (code without runtime data), `365CMS-<version>-full.zip` (complete `CMS/` tree for new installs and manual updates, without `config/app.php`, which the installer writes) and the manifest `update.json` (`sha256` of the update package, `full_package_sha256` of the full package). The checksums of all published files are in `RELEASE/PUBLIC/SHA256SUMS`, the update notes in `RELEASE/README-<version>.md`. Since 4.2.21 the packages are not signed; the updater checks the allowed host, the SHA-256 checksum and that the version is newer than the installed one. The signature check from 4.2.9 (`CMS_UPDATE_SIGNATURE_MODE`, `CMS_UPDATE_TRUST_ANCHORS`) only applies once a trust anchor is configured.

Order: backup, `check_updates`, install core, run the database update, then plugins and theme. Core updates keep `backups/`, `cache/`, `config/`, `config.php`, `logs/`, `marketplace/`, `private/` and `uploads/`; in `plugins/` and `themes/` only the shipped `cms-importer` and `cms-default` are replaced. Since 4.3.6 a core update also leaves other files in the CMS directory alone (`.well-known/`, `.user.ini`, `robots.txt`, verification files and the like; only entries listed in `core/core-root-entries.json` are removed) and keeps a customised `.htaccess` as `.htaccess.bak-<version>`; carry your changes over to the new `.htaccess`, then delete the backup ([admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md)). The update to 4.3.6 itself is still run by the updater of 4.3.5, which does not have this protection yet: before that update, back up `.well-known/`, `robots.txt`, `.user.ini`, your own files in the CMS directory and a customised `.htaccess`, and copy them back afterwards. For a manual update, verify the package (in `RELEASE/PUBLIC/`: `sha256sum -c --ignore-missing SHA256SUMS`; a single downloaded package against `sha256` or `full_package_sha256` in `update.json`), copy the files without these runtime paths and run the database update afterwards, in the admin under `/admin/updates` or with `php CMS/cli.php schema:update --backup` (since 4.3.0). The first request after copying already creates missing tables; `schema:update` then records the new version ([core/CLI.md](core/CLI.md#datenbank-und-update)).

Details: [admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md) and [workflow/UPDATE-DEPLOYMENT-WORKFLOW.md](workflow/UPDATE-DEPLOYMENT-WORKFLOW.md).

**Deutsch**

Core-Updates laufen im Admin unter `/admin/updates` (Capability `manage_settings`). Die Seite liest das Update-Manifest `update.json` aus `core_update_url` (Standard `https://365cms.de/marketplace/core/365cms/update.json`, GitHub-Repository als Rückfall). Das Manifest nennt `version`, `min_php`, `schema_version`, `download_url` und `checksum_sha256`; ohne gültige SHA-256-Prüfsumme bietet die Seite nur die manuelle Installation an.

Seit 4.3.4 liegen die Pakete des aktuellen Release unter `RELEASE/PUBLIC/core/365cms/` (Inhalt von `https://365cms.de/marketplace/core/365cms/`): `365CMS-<Version>-update.zip` (Code ohne Laufzeitdaten), `365CMS-<Version>-full.zip` (vollständiger `CMS/`-Baum für Neuinstallation und manuelles Update, ohne `config/app.php`, die der Installer schreibt) und das Manifest `update.json` (`sha256` des Update-Pakets, `full_package_sha256` des Vollpakets). Die Prüfsummen aller veröffentlichten Dateien stehen in `RELEASE/PUBLIC/SHA256SUMS`, die Hinweise zum Update in `RELEASE/README-<Version>.md`. Seit 4.2.21 sind die Pakete nicht signiert; der Updater prüft den erlaubten Host, die SHA-256-Prüfsumme und dass die Version neuer als die installierte ist. Die Signaturprüfung aus 4.2.9 (`CMS_UPDATE_SIGNATURE_MODE`, `CMS_UPDATE_TRUST_ANCHORS`) greift erst, wenn ein Vertrauensanker eingetragen ist.

Reihenfolge: Backup, `check_updates`, Core installieren, Datenbank-Update ausführen, danach Plugins und Theme. Core-Updates lassen `backups/`, `cache/`, `config/`, `config.php`, `logs/`, `marketplace/`, `private/` und `uploads/` unangetastet; in `plugins/` und `themes/` werden nur die mitgelieferten `cms-importer` und `cms-default` ersetzt. Seit 4.3.6 bleiben auch andere Dateien im CMS-Verzeichnis stehen (`.well-known/`, `.user.ini`, `robots.txt`, Verifizierungsdateien u. Ä.; entfernt wird nur, was `core/core-root-entries.json` nennt), und eine angepasste `.htaccess` bleibt als `.htaccess.bak-<Version>` erhalten; eigene Anpassungen in die neue `.htaccess` übernehmen und die Sicherung danach löschen ([admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md)). Beim Update auf 4.3.6 arbeitet noch der Updater von 4.3.5, der diesen Schutz nicht kennt: vorher `.well-known/`, `robots.txt`, `.user.ini`, eigene Dateien im CMS-Verzeichnis und eine angepasste `.htaccess` sichern und danach zurückkopieren. Bei einem manuellen Update das Paket prüfen (in `RELEASE/PUBLIC/`: `sha256sum -c --ignore-missing SHA256SUMS`; ein einzeln geladenes Paket gegen `sha256` bzw. `full_package_sha256` aus `update.json`), die Dateien ohne diese Laufzeitpfade übertragen und danach das Datenbank-Update ausführen, im Admin unter `/admin/updates` oder mit `php CMS/cli.php schema:update --backup` (seit 4.3.0). Schon der erste Aufruf nach dem Kopieren legt fehlende Tabellen an; `schema:update` setzt danach den Versionsstand ([core/CLI.md](core/CLI.md#datenbank-und-update)).

Details: [admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md) und [workflow/UPDATE-DEPLOYMENT-WORKFLOW.md](workflow/UPDATE-DEPLOYMENT-WORKFLOW.md).

---

## Troubleshooting

**English**

### Redirect to installer or configuration

Usually `CMS/config/app.php` is missing or still contains placeholders such as `YOUR_DATABASE_USER`.

### Database connection fails

Check `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, user grants, and database reachability.

### Pretty URLs do not work

Check Apache rewrite or Nginx `try_files`, the web root, and `SITE_URL` (no typo, no trailing slash, no subdirectory).

### Admin loads but features are missing

Typical causes: missing PHP extensions (`curl`, `zip`, `gd`), directories that are not writable (`cache`, `logs`, `backups`, `uploads`), or a schema that was not migrated to the current version (`v36` since 4.6.0).

Further reading:

- [System architecture](core/ARCHITECTURE.md)
- [Database schema](core/DATABASE-SCHEMA.md)
- [System & monitoring](admin/system-settings/SYSTEM.md)

**Deutsch**

### Weiterleitung auf Installer oder Konfiguration

Meist fehlt `CMS/config/app.php` oder enthält noch Platzhalter wie `YOUR_DATABASE_USER`.

### Datenbankverbindung schlägt fehl

`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, Rechte des Datenbankbenutzers und Erreichbarkeit prüfen.

### Pretty URLs funktionieren nicht

Apache-Rewrite bzw. Nginx-`try_files`, korrektes Webroot und `SITE_URL` prüfen (kein Tippfehler, kein Trailing Slash, kein Unterverzeichnis).

### Admin lädt, aber Teilfunktionen fehlen

Typische Ursachen: fehlende PHP-Erweiterungen (`curl`, `zip`, `gd`), nicht beschreibbare Verzeichnisse (`cache`, `logs`, `backups`, `uploads`) oder ein nicht auf den aktuellen Stand migriertes Schema (`v36` seit 4.6.0).

Weiterführend:

- [Systemarchitektur](core/ARCHITECTURE.md)
- [Datenbank-Schema](core/DATABASE-SCHEMA.md)
- [System & Monitoring](admin/system-settings/SYSTEM.md)

---

## Weitere Hinweise

- **Konfigurationsreihenfolge:** `CMS/index.php` lädt `config/app.php` vor `config.php`. Eigene Konstanten (z. B. `JWT_SECRET`, Debug-Schalter) gehören deshalb in `config/app.php`; nach jedem erneuten Installer-Lauf prüfen, ob sie erhalten geblieben sind (siehe [core/STATUS.md](core/STATUS.md)).
- **Installer-Sperre:** Existiert bereits eine Konfiguration, schreibt der Installer eine Lock-Datei und beantwortet weitere Aufrufe mit HTTP 403 („blocked“), außer für angemeldete Administratoren mit `manage_settings` (seit 4.3.6 nach MFA-Zwang und Passwort-Ablauf wie `update.php`; Neuinstallation nur nach erneuter Passworteingabe). `install.php` trotzdem nach der Installation entfernen oder per Webserver sperren.
- **Mindest-PHP:** `CMS_MIN_PHP_VERSION = 8.4.1` (Prüfung im Willkommensschritt).
- **Cron:** `php CMS/cron.php --task=all` (CLI, seit 4.3.0 auch `php CMS/cli.php cron:run`) oder HTTP-Aufruf mit Token (`?token=…&task=…`); Tasks `all`, `mail-queue`, `hourly`, `daily`, `feeds`, `cms_cron_*`. Crontab: [Cron und Konsole](#cron-and-console--cron-und-konsole), Details: [admin/system-settings/MONITORING.md](admin/system-settings/MONITORING.md#cron).
- **Nach der Installation:** Mailversand testen ([admin/system-settings/MAIL.md](admin/system-settings/MAIL.md)), erstes Backup anlegen ([admin/system-settings/BACKUP.md](admin/system-settings/BACKUP.md)), Sicherheits-Audit ausführen ([admin/security/SECURITY-AUDIT.md](admin/security/SECURITY-AUDIT.md)).
- **Updates und Deployments:** Abschnitt [Updates](#updates--aktualisieren), [admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md).
