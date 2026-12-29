# 365CMS – Release-Pakete 4.4.1

Stand 29.12.2026, Datenbankschema `v30`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.1. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

Von 4.4.0 genügen die Schritte 1 und 2. Schritte 3 und 4 und die Hinweise darunter gelten beim Update von 4.3.x.

1. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v30`).
4. *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

Vor dem Update beachten:

- Läuft der Cron als root, ihn vor dem Update in die Crontab des Webserver-Benutzers umziehen (`crontab -u www-data -e`). `php cli.php check` meldet einen Lauf als root in der Zeile `cron_user`.
- Sollen Menülinks auf englischen Seiten weiter zu einer anderen Seite führen, im *Menü-Editor* unter *Weitere Sprachen* die gewünschte URL eintragen.
- *Einstellungen → Zeitzone* prüfen: Steht dort eine andere Zone als in `config/app.php`, zeigen Editor und Website ab dem Update die Uhrzeiten dieser Zone. Geplante Beiträge erscheinen zum selben Moment wie zuvor.
- `published_at` und `post_tag_rel.sort_at` werden von `TIMESTAMP` auf `DATETIME` umgestellt. Bei Tabellen über 5.000 Zeilen übernimmt das *Updates → Datenbank*; vorher eine Sicherung anlegen.
- Schema v30: Tabellen `custom_field_groups`, `custom_fields`, `content_types`, `content_entries`, `content_entry_revisions`, `content_translations`, `content_translation_revisions`, `link_targets`, `link_usages`, `content_edit_locks`, `api_clients` und `api_client_usage`, Spalte `custom_fields_json` an Beiträgen, Seiten, ihren Revisionen, Downloads und Einträgen der Wissensdatenbank.
- Untertitel: Sind die Einstellungen der Mediathek schon einmal gespeichert worden, dort den Dateityp `vtt` erlauben.
- Haben englische Seiten eigene Suchtitel nötig, diese nach dem Update unter *Übersetzungen → SEO* eintragen; bisher erschienen dort die deutschen Angaben.

Beim Update von 4.3.10 oder älter gelten zusätzlich die Hinweise zu den übersprungenen Versionen im Changelog.

## Hinzugefügt
- *Medien → Bild bearbeiten*: Fokuspunkt je Bild. Schneidet das Theme ein Bild zu, bleibt diese Stelle sichtbar. `cms-default` und die Inhaltsblöcke beachten ihn, andere Themes ergänzen `object-position: var(--cms-focus, 50% 50%)`.
- *Medien → Bild bearbeiten*: Bilder frei oder in festem Seitenverhältnis zuschneiden, als neue Datei oder anstelle des Originals.
- *Medien → Datei ersetzen* für jede Datei, bisher nur für Beitragsbilder. Name, Adresse und alle Verweise bleiben, Bildgrößen, WebP und AVIF entstehen neu.
- Große Dateien werden in Teilstücken hochgeladen, auch über die Grenzen von PHP hinaus. Nach einem Verbindungsabbruch geht der Upload weiter, wo er aufgehört hat. Gilt für Mediathek und Mitgliederbereich.
- *KI-Dienste*: Vorschläge für Alternativtexte in der Mediathek. Ab Werk aus; gespeichert wird nur, was jemand übernimmt.
- REST-API: Fokuspunkt je Datei als `focus`. Export und Import nehmen ihn mit. Helfer `MediaPresentation::focusForUrl()` für Themes.

## Geändert
- *Medien → Einstellungen*: „Maximale Dateigröße“ reicht bis 2048 MB, bisher 256 MB.
- Bilder, für die der Arbeitsspeicher nicht reicht, werden beim Upload mit einem Hinweis abgelehnt.

## Behoben
- Nach dem Ersetzen eines Bildes zeigten die erzeugten Größen, WebP- und AVIF-Fassungen weiter das alte Bild.
- Browser zeigten ein ersetztes Bild bis zu 31 Tage lang in der alten Fassung.
- Ein Bild mit anderem Seitenverhältnis erschien nach dem Ersetzen in Inhalten verzerrt.
- Dateigröße und Dateityp in der Mediendatenbank blieben nach dem Ersetzen auf dem alten Stand.
- Breite Dialoge im Adminbereich waren auf 600 Pixel begrenzt.

Alle Änderungen aus 4.4.0 stehen im Changelog.
