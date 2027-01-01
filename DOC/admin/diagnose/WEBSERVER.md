# 365CMS Projektdokumentation | Admin: Webserver & .htaccess

> **Stand:** 2027-01-01 | **Version:** 4.5.1 | **Status:** Stable
>
> **Route:** `/admin/webserver` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_webserver`

## English (summary)

The page lists every folder that needs its own `.htaccess`, shows whether the file exists, reports errors with line numbers and repairs them. It detects the web server or lets you choose it, prints matching rules for nginx and Caddy, writes a `web.config` for IIS, and shows tips for the control panel of common hosting providers. Every change is backed up and tested over HTTP; if the site starts answering with a server error, the change is rolled back.

## Deutsch

### Webserver

Das CMS erkennt den Webserver an `SERVER_SOFTWARE` und verwandten Angaben. Ein vorgeschaltetes nginx ist für PHP nicht sichtbar; dafür „nginx vor Apache“ von Hand wählen.

| Webserver | Was das CMS tut |
|---|---|
| Apache, LiteSpeed Enterprise, nginx vor Apache | `.htaccess`-Dateien prüfen, anlegen und reparieren |
| OpenLiteSpeed | wie Apache; der Server übernimmt im Wesentlichen nur Rewrite-Regeln und braucht nach Änderungen einen Neustart |
| nginx, Caddy | Regeln zum Einfügen in die Server-Konfiguration anzeigen; geprüft wird über die Live-Prüfung |
| IIS | `web.config` im Hauptordner anlegen oder ergänzen (Modul „URL Rewrite“ nötig) |

Die Regeln für IIS entstehen aus der mitgelieferten `.htaccess`. Sie sind nicht auf einem echten IIS getestet.

### Ordner

- **Mit eigener `.htaccess`:** Hauptordner, `config/`, `logs/`, `backups/`, `private/`, `uploads/` und `plugins/cms-importer/reports/`. Ordner außerhalb des Webroots (`CMS_BACKUP_PATH`, `CMS_PRIVATE_PATH`, `LOG_PATH`) brauchen keine.
- **Vom Hauptordner mitgeschützt:** `core/`, `cache/`, `install/`, `uploads/member/`, `uploads/import/`.
- **Weitere gefundene Dateien:** `.htaccess` in Plugins, Themes und Unterordnern von `uploads/`. Zeilen, die dort Code ausführen lassen, meldet das CMS als Fehler.

### Was geprüft wird

- Fehler, auf die Apache mit 500 antwortet: nicht geschlossene Bereiche, Direktiven der Server-Konfiguration, Schreibfehler, ungültige reguläre Ausdrücke und Rewrite-Flags, `php_value` ohne mod_php, gemischte `Options`, BOM, Reste von Versionskonflikten.
- Regeln ohne Wirkung, etwa `RewriteRule` ohne `RewriteEngine On`.
- Veraltete Zugriffsregeln (`Order`, `Deny`) ohne Ausweichregel.
- Unter LiteSpeed Enterprise: `Header … setifempty` außerhalb von `<IfModule !LiteSpeed>` (seit 4.5.1). LiteSpeed sendet daraus eine Kopfzeile namens `setifempty`. „Automatisch beheben“ nimmt die Zeile für LiteSpeed heraus; die Vorgaben für statische Dateien bringt „Zurücksetzen“ mit.
- Fehlende Sperren und Weiterleitungen im Hauptordner. Das CMS wertet die Regeln für Beispielpfade aus; eigene Schreibweisen zählen also.

### Beheben, Zurücksetzen, Wiederherstellen

- **Automatisch beheben** korrigiert nur die gemeldeten Zeilen und ergänzt fehlende Regeln. Eigene Regeln bleiben stehen, unzulässige Zeilen werden auskommentiert (`# 365CMS deaktiviert:`).
- **Zurücksetzen** ersetzt die Datei durch die Fassung des CMS.
- Vor jeder Änderung entsteht eine Sicherung unter `private/htaccess-backups/` (20 je Datei). Danach ruft das CMS die Website auf. Antwortet sie neu mit einem Serverfehler oder 404, wird die Änderung zurückgenommen. Erreicht der Server die eigene Adresse nicht, weist die Meldung darauf hin.

Ist die Website trotzdem nicht erreichbar: Datei per FTP umbenennen und die Fassung aus `core/Services/WebServer/templates/htaccess.txt` als `.htaccess` in den Hauptordner legen.

### Live-Prüfung

Das CMS legt kurz eine Testdatei mit zufälligem Namen in jeden geschützten Ordner und ruft sie über `SITE_URL` ab. „Erreichbar“ heißt, dass der Webserver den Ordner nicht sperrt, auch wenn die `.htaccess` stimmt. Häufige Gründe sind `AllowOverride None` oder ein vorgeschaltetes nginx.

### Hoster

Die Tipps stammen von den Hilfeseiten der Anbieter und verlinken ihre Quelle. Gepflegt werden sie in `CMS/core/Services/WebServer/HosterCatalog.php`.
