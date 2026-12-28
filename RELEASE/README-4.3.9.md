# 365CMS – Release-Pakete 4.3.9

Stand 28.12.2026, Datenbankschema `v29`, PHP ab 8.4.1, Theme `cms-default` 1.2.0. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update von 4.3.8

1. `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. Datenbank-Update ausführen: `php cli.php schema:update --backup` oder *System → Updates → Datenbankschema*. Das Schema bleibt `v29`.
4. Den Admin im Browser einmal neu laden.
5. *Diagnose → Webserver* öffnen und die Live-Prüfung starten.

Beim Update von 4.3.5 oder älter gelten zusätzlich die Upgrade-Hinweise zu 4.3.6 im Changelog (eigene Dateien im CMS-Verzeichnis vorher sichern, Schema `v29`, Suchindex neu aufbauen).

## Hinzugefügt
- *Performance → Datenbank-Wartung*: „Alte Revisionen bereinigen“ behält je Beitrag und Seite die neuesten 20, 10 oder 5 Revisionen, zeigt vorher die Zahl der betroffenen Einträge und gibt den Platz frei. Vorher entsteht ein Datenbank-Backup.
- Die Seite zeigt Größe und Anteil der Revisionen und verlinkt bei großen Tabellen die passende Stelle zum Aufräumen.
- Neue Testsuite `performance-database`.

## Geändert
- Die Serverlast wird auf allen Performance-Seiten nur noch angezeigt und nicht mehr bewertet. Auf gemeinsam genutzten Servern ist sie dauerhaft hoch. Speicherwerte sind als Werte des Servers gekennzeichnet; eine hohe prozentuale Belegung warnt nur noch, wenn weniger als 20 GB frei sind.
- „Tabellen optimieren“ baut nur noch Tabellen neu auf, bei denen es sich lohnt (mindestens 8 MB und 10 % frei). Gibt es nichts zu tun, entsteht kein Backup.
- „Tabellen reparieren“ erscheint nur, wenn es Tabellen gibt, für die das gilt. Die doppelten Tabellenlisten sind zusammengelegt.
- Der Dialog zum Zurückspielen nennt die Folge: Alles, was seit dem Backup gespeichert wurde, geht verloren.
- Die Firewall löscht Zählzeilen des Rate-Limits (eine je Seitenaufruf, mit IP-Adresse und Browserkennung) nach 2 Stunden statt nach 7 Tagen. Sperren und Regeltreffer bleiben 7 Tage.

## Behoben
- „Revisionen“ zählte nur Seiten; die Revisionen der Beiträge fehlten, auch in der Übersicht.
- Einzelne abgelaufene Sitzungen und normale InnoDB-Reserven senkten den Wert „DB-Health“.
- Abgelaufene Einträge der Tabelle `cache` blieben dauerhaft liegen.

## Hinweis zum Sicherheitsprotokoll

Mit eingeschalteter Firewall schrumpft `security_log` nach dem Update innerhalb einiger Stunden. Danach schlägt *Performance → Datenbank-Wartung* die Tabelle zum Optimieren vor; erst das gibt den Platz frei.

## Änderungen aus 4.3.8

*Diagnose → Webserver* prüft und repariert `.htaccess`-Dateien. Die mitgelieferte `.htaccess` führt auf Apache mit `mod_brotli` nicht mehr zu Fehler 500. Einzelheiten stehen im Changelog.
