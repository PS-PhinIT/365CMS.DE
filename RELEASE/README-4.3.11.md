# 365CMS – Release-Pakete 4.3.11

Stand 29.12.2026, Datenbankschema `v29`, PHP ab 8.4.1, Theme `cms-default` 1.2.0. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update von 4.3.10

1. `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen. Das Schema bleibt `v29`.
3. Backup anlegen, dann unter *Performance → Medien-Optimierung* „Verweise prüfen“ und „Verweise reparieren“ ausführen. Als fehlend gemeldete Bilder neu hochladen.

Beim Update von 4.3.9 oder älter gelten zusätzlich die Hinweise zu den übersprungenen Versionen im Changelog.

## Hinzugefügt
- *Performance → Medien-Optimierung → Verweise auf fehlende Bilder*: prüft alle Inhalte einschließlich englischer Fassungen, Revisionen und Hub-Sites. Gibt es eine andere Fassung des Bildes, wird der Verweis umgestellt; Originale aus der Sicherung der WebP-Konvertierung werden zurückgeholt. Bilder ohne jede Fassung nennt die Meldung mit Fundstelle. Auf der Konsole: `media:repair-references` (mit `--dry-run`).
- *Dokumentation*: Fehlt sie auf dem Server, lässt sie sich mit „Von GitHub laden“ vollständig aus dem Ordner `DOC` des Repositorys holen und später aktualisieren. Jede Datei wird gegen die Prüfsumme von GitHub geprüft, unveränderte werden nicht erneut geladen.

## Behoben
- *Dokumentation*: Die Seite zeigte ohne den Ordner `DOC` nur eine Fehlermeldung. Der bisherige Abruf verlangte eine Prüfsumme in der Konfiguration und scheiterte dann an der Größe des Repositorys. Die Konstanten `CMS_DOCS_SYNC_BUNDLE_SHA256` und `CMS_DOCS_SYNC_BUNDLE_FILES` haben keine Wirkung mehr.
- *Updates* löschen den Ordner `DOC` nicht mehr.
- **Fehlende Bilder in englischen Beiträgen:** Die WebP-Konvertierung mit „Originale ersetzen“ stellte bis 4.3.6 nur den deutschen Inhalt um. Englische Fassungen zeigten weiter auf die gelöschten PNG- und JPG-Dateien. `/media-file` liefert jetzt die vorhandene WebP-Fassung; die Verweise selbst stellt die neue Reparatur um.
- *Protokolle*: Dieselbe Warnung steht höchstens einmal je Stunde in der Datei, mit der Zahl der Wiederholungen. Bisher schrieb zum Beispiel ein veraltetes Plugin bei jedem Seitenaufruf dieselben Zeilen und verdeckte alles andere. Fehler werden weiter einzeln geschrieben. Die Konstante `LOG_REPEAT_SECONDS` ändert die Zeit, `0` schaltet das ab.
