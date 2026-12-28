# 365CMS – Release-Pakete 4.3.8

Stand 28.12.2026, Datenbankschema `v29`, PHP ab 8.4.1, Theme `cms-default` 1.2.0. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update von 4.3.7

1. `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. Datenbank-Update ausführen: `php cli.php schema:update --backup` oder *System → Updates → Datenbankschema*. Das Schema bleibt `v29`.
4. Den Admin im Browser einmal neu laden.
5. *Diagnose → Webserver* öffnen und die Live-Prüfung starten.

Beim Update von 4.3.5 oder älter gelten zusätzlich die Upgrade-Hinweise zu 4.3.6 im Changelog (eigene Dateien im CMS-Verzeichnis vorher sichern, Schema `v29`, Suchindex neu aufbauen).

## Hinzugefügt
- *Diagnose → Webserver* (`/admin/webserver`): prüft alle `.htaccess`-Dateien, zeigt Fehler mit Zeilennummer und behebt sie auf Klick, einzeln oder gesammelt. Eine Liste zeigt je Ordner, ob die nötige `.htaccess` vorhanden ist.
- Der Webserver wird erkannt oder von Hand gewählt: Apache, LiteSpeed, OpenLiteSpeed, nginx, nginx vor Apache, IIS, Caddy. Für nginx und Caddy zeigt die Seite fertige Regeln, für IIS legt sie eine `web.config` an oder ergänzt sie.
- Fehlende Sperren und Weiterleitungen in der Haupt-`.htaccess` werden ergänzt, eigene Regeln bleiben stehen.
- Vor jeder Änderung entsteht eine Sicherung unter `private/htaccess-backups/`. Danach ruft das CMS die Website auf und nimmt die Änderung zurück, wenn sie neu mit einem Serverfehler antwortet.
- Live-Prüfung: ruft in jedem geschützten Ordner kurz eine Testdatei über die Adresse der Website ab und zeigt, ob die Sperren wirklich greifen.
- Tipps für das Kundencenter von Hostinger, IONOS, Hetzner, SiteGround, STRATO, Host Europe, DomainFactory, ALL-INKL, netcup, Mittwald, webgo und OVHcloud, jeweils mit Link zur Hilfeseite.
- Neue Testsuite `webserver-config`; mit installiertem Apache, nginx und PHP-FPM prüft sie gegen die echten Server.

## Behoben
- Die mitgelieferte `.htaccess` enthielt `BrotliCompressionQuality`. Apache erlaubt die Direktive nur in der Server-Konfiguration und antwortete mit aktivem `mod_brotli` auf jede Anfrage mit 500. Die Zeile ist entfernt, die Brotli-Komprimierung bleibt aktiv.

## Bekannte offene Punkte

- Die Regeln für IIS sind nicht auf einem echten IIS getestet. Die Hoster-Tipps beruhen auf den Hilfeseiten der Anbieter (Stand 28.12.2026).

## Änderungen aus 4.3.7

WebP-Massenkonvertierung unter *Performance → Medien-Optimierung* korrigiert (Zähler, automatische Batches, Verweise). Einzelheiten stehen im Changelog.
