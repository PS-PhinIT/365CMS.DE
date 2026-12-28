# 365CMS – Release-Pakete 4.3.7

Stand 28.12.2026, Datenbankschema `v29`, PHP ab 8.4.1, Theme `cms-default` 1.2.0. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update von 4.3.6

1. `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. Datenbank-Update ausführen: `php cli.php schema:update --backup` oder *System → Updates → Datenbankschema*. Das Schema bleibt `v29`.
4. Den Admin im Browser einmal neu laden.

Beim Update von 4.3.5 oder älter gelten zusätzlich die Upgrade-Hinweise zu 4.3.6 im Changelog (eigene Dateien im CMS-Verzeichnis vorher sichern, Schema `v29`, Suchindex neu aufbauen).

## Hinzugefügt
- *Performance → Medien-Optimierung*: „Batch konvertieren“ verarbeitet alle offenen Bilder und teilt sie selbst in Batches auf (Standard 25, höchstens 200 Bilder je Batch). Die Seite zeigt Fortschritt und Batch („Batch 3 von 12“); der Lauf lässt sich pausieren, fortsetzen und abbrechen. Wird die Seite geschlossen, setzt der stündliche Cron den Auftrag fort. Neuer Auftragstyp `media_webp` (`Media\WebpConversionService`), Schritte über `/admin/media-tools-api` (`job=webp`, verlangt zusätzlich `manage_settings`).
- Zwei neue Kennzahlen neben „Konvertierbare Bilder“: „Mit WebP-Fassung“ und „Übersprungen“ mit Gründen (WebP wäre nicht kleiner, animiertes GIF, gleichnamiges Bild mit anderer Endung, nicht lesbar oder zu groß). Übersprungene Bilder werden erst wieder verarbeitet, wenn sich die Datei ändert oder „Übersprungene Bilder erneut versuchen“ gewählt ist.
- Neue Testsuite `webp-conversion` (Bestand, Batches, Ersetzen mit Verweisen, Zurückrollen, Abbruch, Cron).

## Geändert
- **WebP-Konvertierung ohne „Originale ersetzen“** legt nur noch WebP-Dateien neben die Originale und ändert keine Inhalte. Das CMS liefert sie über `<picture>` aus. Bis 4.3.6 wurden dabei auch die Verweise auf WebP umgestellt.
- **Mit „Originale ersetzen“** werden Verweise zusätzlich in englischen Inhalten und Auszügen, Hub-Sites, Downloads, Formularen, Bausteinen, Knowledgebase, Landing-Bereichen, Theme-Einstellungen und Revisionen umgestellt, auch in der Form `/media-file?path=…`. Bereits konvertierte Originale gehören zum Lauf. Steht ein Bild an einer Stelle, die nicht umgestellt wird (Einstellungen, Benutzerprofile, Newsletter, Plugins), bleibt das Original, und der Lauf nennt die Stelle.
- Das Zurückrollen einer WebP-Konvertierung läuft ebenfalls als Auftrag in Batches. Das Rollback-Manifest entsteht je Bild vor der Änderung, auch ein abgebrochener Lauf lässt sich zurückrollen. Manifeste bis 4.3.6 funktionieren weiter.
- „Tabellen reparieren“ meldet bei reinen InnoDB-Datenbanken „Keine Reparatur nötig“ statt eines Fehlers.

## Behoben
- „Konvertierbare Bilder“ blieb nach jeder WebP-Konvertierung gleich: Die Zahl enthielt auch Bilder, die schon eine WebP-Fassung hatten. Sie zählt jetzt nur noch Bilder ohne aktuelle Fassung.
- Ab dem zweiten Aufruf von „Batch konvertieren“ kam kein Bild mehr dazu („Keine geeigneten Bilder …“), weil jeder Lauf wieder bei den ersten Dateien begann und bereits konvertierte ins Limit zählten.
- Beim Umstellen der Verweise wurden auch gleichnamige Bilder anderer Ordner und Adressen fremder Websites geändert. `media.filepath` bekam den Vorsatz `uploads/`, dadurch ging der Alt-Text verloren.
- Die Konvertierung brach auf Installationen ohne die Tabelle `seo_meta` ab.
- Die Konvertierung wandelte animierte GIFs in ein Standbild um, beachtete die EXIF-Ausrichtung und die Pixelgrenze nicht und ließ `bild.jpg` und `bild.png` dieselbe WebP-Datei überschreiben. Nach dem Ersetzen lieferte der Seiten-Cache weiter das entfernte Original aus.
- Die Erkennung animierter GIFs übersah kurze Animationen ohne Schleifenangabe und Animationen mit großem ersten Bild; das betraf auch AVIF.
- „Bibliothek“, „WebP-Dateien“ und „Fehlende Alt-Texte“ unter *Performance → Medien-Optimierung* zählten nur Datenbankeinträge statt der vorhandenen Dateien. Erzeugte Größen und WebP-Fassungen gelten nicht als Bilder ohne Alt-Text; der Wert „Medien-Health“ kann dadurch sinken.
- Der Medienjob unter *Medien → Einstellungen* behielt WebP-Dateien, die größer waren als das Original, und erneuerte die WebP-Fassungen der Vorschaubilder nicht.
- *Performance → Medien-Optimierung* las bei jedem Aufruf die Maße aller Bilder; jetzt nur noch die der zehn größten.

## Bekannte offene Punkte

- Beim Upload entsteht nur für das Original sofort eine WebP-Fassung, nicht für die Größen `-small` bis `-banner`. Diese zählen bis zum nächsten Lauf als konvertierbar.

## Speicherplatz

Sicherungen ersetzter Originale liegen unter `cache/performance-webp-backups/`. Erst löschen, wenn kein Zurückrollen mehr nötig ist.
