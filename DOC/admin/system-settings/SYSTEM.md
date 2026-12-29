# 365CMS Projektdokumentation | Admin: Allgemeine Einstellungen

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Stable
> **Route:** `/admin/settings` (Tabs `general`, `content`) | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_settings`

## English (summary)

`/admin/settings` (`CMS/admin/settings.php` → `CMS/admin/modules/settings/SettingsModule.php` → `CMS/admin/views/settings/general.php`) holds the site-wide configuration. Tab `general` covers website identity, localisation, mail hints, member/registration hints, marketplace and update endpoints, maintenance mode and advanced options; tab `content` is described in [../pages-posts/SETTINGS.md](../pages-posts/SETTINGS.md). Actions: `save`, `run_site_url_migration`, `repair_imported_slugs`.

**Important:** `save` writes most values to `cms_settings` and updates only `SITE_NAME`, `SITE_URL`, `ADMIN_EMAIL` and `CMS_DEBUG` in `CMS/config/app.php`. Other constants such as `LDAP_*`, `JWT_*`, `SMTP_*`, `CMS_HTTPS_REDIRECT_STRATEGY` or the time zone are kept. The file is rebuilt from the template, resetting such constants, only if one of the four constants is missing or defined more than once, the rebuild keeps `CMS_ENCRYPTION_KEY`, `CMS_ENCRYPTION_KEYS_PREVIOUS` and `CMS_BACKUP_PATH`. Since 4.3.6 the rebuild (and the installer's update or reinstall) also carries over every constant the template does not know (for example `CMS_UPDATE_TRUST_ANCHORS`, `CMS_UPDATE_SIGNATURE_MODE`, `CMS_LOCK_PATH`) into a marked block "Eigene Konstanten" at the end of the file; a constant whose value uses a PHP variable, that is defined only under a condition (`if`/`else`, `?:`, `&&`, `||`, inside a function) or more than once, or a top-level `const` declaration stops the write with an error instead of being dropped or carried over without its condition. Allowed guards: `defined('X') || define('X', …);` and `if (!defined('X')) { define('X', …); }` without `else`. Comments inside the value (`define('X', true // switch` followed by a line break and `);`) are dropped, because in the one-line form the closing `);` would end up inside the comment. After merging, both writers also check that every constant of the previous file is still defined in the new one and stop with an error ("Konstante(n) … würden beim Neuschreiben verloren gehen") otherwise. The installer, like the settings page, checks the complete file for PHP syntax before writing and keeps the previous file if it does not parse. Before every change the previous file is copied to `config/app.backup-<date>.php` with mode `0640`, and the last five copies are kept. Saving without changes leaves `config/app.php` untouched.

## Deutsch

### Tab „Allgemein“

| Bereich | Felder (Option) | Hinweise |
|---|---|---|
| Website | Name (`site_name`), Beschreibung (`site_description`), URL (`site_url`), Logo (`site_logo`), Favicon (`site_favicon`), Admin-E-Mail (`admin_email`) | URL muss gültig sein; Logo/Favicon als Medienreferenz |
| Kontaktangaben (seit 4.2.13) | Empfänger-E-Mail (`contact_email`), angezeigte E-Mail (`contact_email_display`), Telefon (`contact_phone`), Anschrift (`contact_address`), Erreichbarkeit (`contact_hours`) | Ungültige Adressen werden leer gespeichert; Texte ohne HTML, Telefon bis 60, Anschrift und Erreichbarkeit bis 500 Zeichen. Leser: Kontaktseite des Standard-Themes (`/contact`), Empfängerkette des Formular-Mailers (Formular → `contact_email` → *Formulare › Einstellungen* → `ADMIN_EMAIL`) und Sperrhinweis der Community. Bis 4.2.12 gab es kein Eingabefeld; ein externes Theme konnte die Zeilen selbst schreiben, solche Werte bleiben erhalten |
| Lokalisierung | Sprache (`language`: de, en, fr, es, it, nl, pl, pt), Zeitzone für Redaktionskalender und Community (`timezone`, z. B. Europe/Berlin, Europe/Vienna, Europe/Zurich, UTC …), Datums-/Zeitformat (`date_format`, `time_format`) | Die Zeitzone wirkt nur im Redaktionskalender (Anzeige und Verschieben von Terminen) und in den Datumsangaben der Community. PHP-Zeitzone und Datenbanksitzung bleiben bei der Serverzeitzone aus `config/app.php` (`date_default_timezone_set`, Standard `Europe/Berlin`); danach richten sich Veröffentlichungsplanung, Editor, Theme-Datumsausgaben und Feeds. Eine abweichende Wahl zeigt daher im Kalender andere Uhrzeiten als im Editor. Die globale Anwendung der Option ist für 4.4 vorgesehen (mit Migration und Upgrade-Hinweis) |
| Mail-System | Hinweis und Link auf `/admin/mail-settings` | eigentliche Konfiguration siehe [MAIL.md](MAIL.md) |
| Inhalte | Beiträge pro Seite (`posts_per_page`, 1–100), Kommentare aktiv (`comments_enabled`) | „Beiträge pro Seite“ gilt seit 4.1.0 für Blog-Übersicht, Kategorie-, Schlagwort- und Autorenarchiv (ohne gespeicherten Wert: Blog 9, Archive 10). Benutzer-/Auth-Optionen liegen unter `/admin/user-settings` |
| Marketplace & Updates | Marketplace aktiv (`marketplace_enabled`; aus = Menüeinträge, Buttons und die Seiten `/admin/plugin-marketplace` und `/admin/theme-marketplace` gesperrt), Marketplace-Übersicht (`marketplace_public_url`), Plugins-Index (`plugin_registry_url`), Themes-Index (`theme_registry_url`), Plugins-Basis (`plugin_marketplace_base_url`), Themes-Basis (`theme_marketplace_url`), Public Einreichung (`marketplace_submit_url`), CMS-Update-Feed (`core_update_url`) | Standard: `https://365cms.de/marketplace-public`, `…/marketplace/plugins/index.json`, `…/marketplace/themes/index.json`, `…/marketplace/plugins`, `…/marketplace/themes`, `…/marketplace-submit`, `…/marketplace/core/365cms/update.json` (zentral in `MarketplaceEndpoints`) |
| Wartungsmodus | `maintenance_mode`, `maintenance_message` | Seit 3.4.12 aktiv: Besucher erhalten HTTP 503 mit der Nachricht (erlaubt `<p><strong><em><br>`), API-Aufrufe JSON. Erreichbar bleiben eingeloggte Admins, `/admin/*`, Login-/Passwort-/MFA-/SSO-Routen, `/health`, die Zahlungs-Webhooks `/payments/webhook/*` sowie seit 4.2.17 die unter *Rechtliches* zugeordneten, veröffentlichten Seiten für Impressum, Datenschutzerklärung und Barrierefreiheitserklärung (§ 5 DDG); die Wartungsseite verlinkt diese drei Seiten. Seit 4.3.6 gilt die Wartung auch für den direkt ausgelieferten Checkout `orders.php` (`Router::maintenanceResponseFor()`) |
| Erweitert | `robots_txt` | Tracking-IDs (GA4, Tag Manager, Pixel) unter *SEO › Analytics*, siehe [../seo/ANALYTICS.md](../seo/ANALYTICS.md). Das frühere Feld `google_analytics` wurde nie ausgegeben und ist seit 4.1.0 entfernt |

### Site-URL-Migration (`run_site_url_migration`)

Nach einem Domainumzug ersetzt die Aktion die alte Domain (`migrate_from_site_url`) durch die neue in allen relevanten Tabellen und Spalten, u. a. `settings`, `user_meta`, Inhalte/Auszüge/Beitragsbilder von `pages` und `posts`, `landing_sections`, `plugins`, `plugin_meta`, `theme_customizations`, `site_tables`, `redirect_rules`, `messages`, `comments`, Logs sowie `mail_queue`. Vorher **unbedingt ein Backup** anlegen ([BACKUP.md](BACKUP.md)).

Die angezeigte „aktive Runtime-URL“ ist der tatsächlich verwendete Wert aus `SITE_URL`.

### Speichern und `config/app.php`

`SettingsModule::saveSettings()`:

1. validiert alle Felder (Allowlists für Sprache, Zeitzone, Editor, Status; URL-Prüfungen für Marketplace-Endpunkte),
2. ersetzt in `CMS/config/app.php` nur `SITE_NAME`, `SITE_URL`, `ADMIN_EMAIL` und `CMS_DEBUG` (`patchConfigContent()`); alle übrigen Konstanten bleiben erhalten. Die Datei wird vor dem Schreiben auf gültige PHP-Syntax geprüft und atomar mit den Rechten `0640` geschrieben,
3. speichert Optionen in `cms_settings` (`SETTINGS_KEYS`),
4. schreibt eine unveränderte, vom CMS erzeugte statische `robots.txt` neu und verwirft bei geänderter Website-URL die gespeicherten Sitemaps ([../seo/SEO.md](../seo/SEO.md)).

**Sicherungskopien:** Vor jeder Änderung legt das CMS `config/app.backup-<Datum>.php` an. Die Kopie entsteht wie `config/app.php` über eine temporäre Datei (`0600`, danach `0640`) und ist zu keinem Zeitpunkt für andere lokale Konten lesbar; die `.php`-Endung sorgt dafür, dass ein direkter Abruf ohne `.htaccess`-Schutz nichts ausgibt. Aufbewahrt werden die letzten fünf Kopien. Ältere löscht das CMS beim nächsten Speichern, verbliebene Kopien mit Leserechten für alle (z. B. `0644` aus Versionen vor 4.0.0) setzt es auf `0640`. Speichern ohne geänderte Werte schreibt weder `config/app.php` noch eine Kopie.

> **Achtung:** Fehlt eine der vier Konstanten oder ist sie mehrfach definiert, erzeugt das CMS `config/app.php` aus der Vorlage neu. Dabei werden `LDAP_*`, `JWT_*`, `SMTP_*`, HTTPS-/HSTS-Konstanten (`CMS_HTTPS_REDIRECT_STRATEGY`, `CMS_HSTS_*`) und die Zeitzone (`Europe/Berlin`) auf Standardwerte gesetzt; die vorherige Fassung liegt dann als Sicherungskopie vor. Erhalten bleiben seit 4.0.0 `CMS_ENCRYPTION_KEY`, `CMS_ENCRYPTION_KEYS_PREVIOUS` und `CMS_BACKUP_PATH`, damit verschlüsselte Einstellungen, TOTP-Secrets und Backups lesbar und auffindbar bleiben. Seit 4.3.6 übernimmt die Neufassung zusätzlich jede Konstante, die die Vorlage nicht kennt (etwa `CMS_UPDATE_TRUST_ANCHORS`, `CMS_UPDATE_SIGNATURE_MODE`, `CMS_LOCK_PATH` oder eigene Werte), mit unverändertem Wert-Ausdruck in den markierten Block „Eigene Konstanten“ am Dateiende (`defined('X') || define('X', …);`); bis 4.3.5 gingen sie still verloren, ein gesetzter Signaturzwang fiel damit weg. Verwendet der Wert einer solchen Konstante eine PHP-Variable, bricht das Schreiben mit einer Meldung ab und `config/app.php` bleibt unverändert; den Wert dann als festen Wert eintragen. Ebenso bei einer Konstante, die die Datei nur unter einer Bedingung (`if`/`else`, `?:`, `&&`, `||`, in einer Funktion) oder mehrfach definiert, und bei `const X = …;` auf oberster Ebene: Übernommen würde sonst nur die erste Fassung ohne Bedingung, aus `if (staging) { …'off' } else { …'enforce' }` würde still `'off'`. Dann je Konstante eine einzelne `define()`-Zeile ohne Bedingung eintragen (eine Umgebungsabhängigkeit etwa im Wert per `getenv()`). Erlaubt sind die Schutzformen `defined('X') || define('X', …);` und `if (!defined('X')) { define('X', …); }` ohne `else`. Kommentare im Wert (`define('X', true // Schalter`, Zeilenumbruch, `);`) entfallen bei der Übernahme, weil in der einzeiligen Fassung sonst das schließende `);` im Kommentar stünde. Nach dem Zusammenführen prüfen Einstellungsseite und Installer gegen, ob jede Konstante der bisherigen Datei in der neuen definiert ist; fehlt eine, brechen sie mit „Konstante(n) … würden beim Neuschreiben verloren gehen“ ab und `config/app.php` bleibt unverändert. Dasselbe gilt für den Installer (`install.php`: Update bzw. Neuinstallation). Wie die Einstellungsseite prüft er die fertige Datei vor dem Schreiben auf gültiges PHP; lässt sie sich nicht parsen, bricht er mit einer Meldung ab und `config/app.php` bleibt unverändert; eine Datei mit Parse-Fehler würde jede Seite mit HTTP 500 stilllegen. Ein Auslagern nach `CMS/config.php` hilft nicht, weil `CMS/index.php` `config/app.php` zuerst lädt. Mail-Zugangsdaten gehören ohnehin in `/admin/mail-settings` (verschlüsselt in der Datenbank).

### Weitere Systemseiten

| Seite | Dokument |
|---|---|
| Mail & Azure OAuth2 | [MAIL.md](MAIL.md) |
| Module | [MODULES.md](MODULES.md) |
| Backup & Restore | [BACKUP.md](BACKUP.md) |
| Updates | [UPDATES.md](UPDATES.md) |
| Dokumentation | siehe unten |

### Dokumentation (`/admin/documentation`)

`CMS/admin/documentation.php` → `DocumentationModule` zeigt die Markdown- und CSV-Dateien aus dem Ordner `DOC/` neben dem `CMS/`-Verzeichnis als navigierbaren Katalog an (`?doc=<pfad>`; nur `.md`/`.csv`, keine Pfad-Traversal, max. 256 KB je Datei). Relative Links zwischen Dokumenten werden umgeschrieben; ein Anker bleibt erhalten (`?doc=<pfad>#anker`). Überschriften erhalten dafür Anker wie auf GitHub (Kleinschreibung, Leerzeichen als `-`, Umlaute bleiben, Wiederholungen mit `-1`, `-2` …). Links aus `DOC/` hinaus (etwa `../Changelog.md` oder `../../DOC_PLAN/…`) und auf Dateien in `DOC/`, die keine `.md`/`.csv` sind, öffnen die Datei im GitHub-Repository: `https://github.com/<owner>/<repo>/blob/<branch>/…`, abgeleitet aus `CMS_DOCS_SYNC_ZIP_URL` (Standard `PS-PhinIT/365CMS.DE`, Branch `main`). Ist dort keine GitHub-Archivadresse (`https://codeload.github.com/<owner>/<repo>/zip/refs/heads/<branch>`) eingetragen oder läge das Ziel außerhalb des Repositorys, erscheint der Link als reiner Text. Lesend, Capability `manage_settings` oder `manage_system`. `/admin/support` leitet auf diese Seite um.

**Dokumentation laden (Doku-Sync):** Die Installations- und Update-Pakete enthalten den Ordner `DOC/` nicht. Fehlt er, bietet die Seite seit 4.3.11 „Von GitHub laden“ an; ist er vorhanden, steht links „Von GitHub aktualisieren“ mit Datum und Stand des letzten Abrufs (Aktion `sync_docs`, Recht `manage_system`, CSRF `admin_documentation`, beim Ersetzen mit Rückfrage). `DocumentationSyncService` wählt den Weg:

| Weg | Voraussetzung | Konfiguration (`config/app.php`, optional) |
|---|---|---|
| Git | `.git` im Repository-Root, `git` und `exec()` verfügbar | `CMS_DOCS_SYNC_REMOTE` (Standard `origin`), `CMS_DOCS_SYNC_BRANCH` (Standard `main`) |
| GitHub | PHP-Erweiterung cURL, ausgehend HTTPS zu `api.github.com` und `raw.githubusercontent.com` | optional `CMS_DOCS_SYNC_ZIP_URL` (bestimmt auch das Ziel der Links aus `DOC/` hinaus, siehe oben): Repository und Branch, Standard `https://codeload.github.com/PS-PhinIT/365CMS.DE/zip/refs/heads/main` |

`DocumentationGithubSync` fragt den Commit des Branches und die Dateiliste von `DOC/` ab und lädt die Dateien genau dieses Commits. Jede Datei muss zur Prüfsumme (Git-Blob) aus der Liste passen; unveränderte lokale Dateien werden übernommen. Geladen werden nur `.md` und `.csv`. Der Ordner wird erst ersetzt, wenn alles geprüft ist; bei einem Fehler bleibt der bisherige Stand, und die Meldung nennt den Grund. Reichen 40 Sekunden nicht, bleibt der erreichte Stand erhalten und der nächste Klick holt den Rest. GitHub erlaubt ohne Anmeldung 60 Abfragen je Stunde und Adresse, ein Lauf braucht drei. Eigene Dateien in `DOC/` gehen verloren. Core-Updates lassen den Ordner seit 4.3.11 stehen.

Bis 4.3.10 lud der Weg ohne Git das Archiv des ganzen Repositorys und verlangte `CMS_DOCS_SYNC_BUNDLE_SHA256` und `CMS_DOCS_SYNC_BUNDLE_FILES`; beide Konstanten haben keine Wirkung mehr.

### Verwandte Dokumente

[README.md](README.md) · [../pages-posts/SETTINGS.md](../pages-posts/SETTINGS.md) · [../../INSTALLATION.md](../../INSTALLATION.md)
