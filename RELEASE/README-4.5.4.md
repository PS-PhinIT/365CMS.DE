# 365CMS – Release-Pakete 4.5.4

Stand 02.01.2027, Datenbankschema `v35`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.5. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

1. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen. Von 4.5.0 oder älter aus vorher eigene Dateien sichern, siehe unten.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v35`).
4. Nur beim Update von 4.3.x: *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

## Hinweise zu 4.5.4

- Schema v35 mit fünf neuen Tabellen, vorhandene Daten bleiben unverändert. Lege vorher ein Backup an und führe danach das Datenbank-Update aus; gespeicherte Ansichten, der Bericht und „Als Benutzer ansehen“ gehen erst danach.
- Ergänze deine Datenschutzerklärung, bevor du „Als Benutzer ansehen“ einschaltest. Ein Textvorschlag steht neben dem Schalter, er ersetzt keine rechtliche Prüfung.
- Sinkt nach dem Update ein SEO-Wert, fehlen dort meist Alternativtexte. Der Bericht *Barrierefreiheit prüfen* zeigt die Stellen.
- Die tägliche Prüfung braucht einen eingerichteten Cron. Ohne ihn startest du sie im Bericht mit „Jetzt prüfen“.
- Seiten und Kacheln von Plugins sind in der fremden Ansicht gesperrt, bis sich das Plugin als sicher meldet.

Von älteren Versionen aus gelten zusätzlich die Hinweise der übersprungenen Versionen im Changelog.

## Zusätzlich beim Update von 4.3.x

- Läuft der Cron als root, ihn vor dem Update in die Crontab des Webserver-Benutzers umziehen (`crontab -u www-data -e`). `php cli.php check` meldet einen Lauf als root in der Zeile `cron_user`.
- Sollen Menülinks auf englischen Seiten weiter zu einer anderen Seite führen, im *Menü-Editor* unter *Weitere Sprachen* die gewünschte URL eintragen.
- *Einstellungen → Zeitzone* prüfen: Steht dort eine andere Zone als in `config/app.php`, zeigen Editor und Website ab dem Update die Uhrzeiten dieser Zone. Geplante Beiträge erscheinen zum selben Moment wie zuvor.
- `published_at` und `post_tag_rel.sort_at` werden von `TIMESTAMP` auf `DATETIME` umgestellt. Bei Tabellen über 5.000 Zeilen übernimmt das *Updates → Datenbank*; vorher eine Sicherung anlegen.
- Schema v30: Tabellen `custom_field_groups`, `custom_fields`, `content_types`, `content_entries`, `content_entry_revisions`, `content_translations`, `content_translation_revisions`, `link_targets`, `link_usages`, `content_edit_locks`, `api_clients` und `api_client_usage`, Spalte `custom_fields_json` an Beiträgen, Seiten, ihren Revisionen, Downloads und Einträgen der Wissensdatenbank.
- Untertitel: Sind die Einstellungen der Mediathek schon einmal gespeichert worden, dort den Dateityp `vtt` erlauben.
- Haben englische Seiten eigene Suchtitel nötig, diese nach dem Update unter *Übersetzungen → SEO* eintragen; bisher erschienen dort die deutschen Angaben.

Auch die Hinweise zu den übersprungenen Versionen im Changelog gelten.

## Hinzugefügt

- Listenansichten: Beiträge, Seiten, eigene Einträge, Benutzer, Kommentare, Bestellungen und Rechnungen lassen sich über die ganze Liste sortieren, auch mit einem Klick auf den Tabellenkopf.
- Für jede dieser Listen wählst du Spalten und Seitengröße. Mit „Für mich merken“ gilt die Auswahl bei jedem Aufruf.
- Filter, Sortierung, Spalten und Seitengröße speicherst du als Ansicht mit eigenem Namen. Eine davon kann beim Öffnen der Liste zuerst erscheinen.
- Ansichten lassen sich mit allen teilen, die dieselbe Liste öffnen dürfen. Zusätzliche Rechte bekommt dadurch niemand.
- Benutzer und eigene Einträge haben jetzt eine wählbare Seitengröße.
- Neue Karte „Barrierefreiheit prüfen“ im Editor von Beiträgen, Seiten und eigenen Einträgen: Sie nennt zum Beispiel Bilder ohne Alternativtext, nichtssagende Links und übersprungene Überschriften, auch vor dem Speichern.
- Neuer Bericht *Barrierefreiheit prüfen* über alle veröffentlichten Inhalte, mit Filtern nach Art, Sprache, Regel und Gewicht. Funde blendest du mit einem Grund aus, sie bleiben weg, solange sich die Stelle nicht ändert.
- Geprüft wird nach dem Speichern und einmal am Tag. Beides lässt sich im Bericht ausschalten. Der Prüfer sperrt nichts und ist eine Hilfe, kein Nachweis, dass deine Website gesetzliche Vorgaben erfüllt.
- Bildblock und Bildkarussell haben ein eigenes Feld für den Alternativtext. Bleibt es beim Bild leer, gilt weiter die Bildunterschrift.
- „Als Benutzer ansehen“: Du siehst die Website 15 Minuten lang wie ein Mitglied, zum Beispiel um einer Fehlermeldung nachzugehen. Ändern kannst du dabei nichts, und ein Balken auf jeder Seite nennt Konto und Restzeit.
- Neue Seite *Protokoll „Als Benutzer ansehen“*: wer wann welches Konto mit welchem Grund angesehen hat und welche Seiten aufgerufen wurden. Einträge löscht das CMS nach 180 Tagen, die Frist ist einstellbar, mindestens 90 Tage.
- Die Auskunft nach DSGVO enthält eigene Listenansichten und jede Ansicht des eigenen Kontos mit Zeit und Grund.
- Zwei neue Rechte: `lists.share` und `users.view_as`. Nach dem Update hat sie nur die Rolle Administrator.
- Für Entwickler: Filter `cms_admin_list_columns` und `cms_view_as_safe_routes`, Hooks `cms_accessibility_checked`, `cms_view_as_started` und `cms_view_as_ended` sowie die Angabe `view_as_safe` für Kacheln im Mitgliederbereich.

## Geändert

- Die Sortierung von Beiträgen und Seiten gilt für die ganze Liste, bisher nur für die sichtbare Seite.
- Der Papierkorb eigener Einträge zeigt das zuletzt Gelöschte zuerst.
- Das *SEO-Audit* zählt Bilder ohne Alternativtext auch in Bild-, Galerie- und Karussellblöcken. Der SEO-Wert einzelner Inhalte kann dadurch sinken, obwohl du nichts geändert hast.

## Behoben

- Dateianhänge ohne Titel zeigen jetzt den Dateinamen oder „Download“. Bisher war der Link leer.
- Bilder innerhalb eines Absatzes erscheinen wieder, wenn ein Inhalt als reines HTML gespeichert ist, zum Beispiel nach einer Übernahme.
- Sehr lange Inhalte in reinem HTML bereitet das CMS deutlich schneller auf.
- Nach einem Update am Tag der Veröffentlichung konnte die Website stundenlang langsamer laufen, weil PHP die neuen Dateien nicht zwischenspeicherte. Künftige Updates setzen die Zeit der Dateien richtig.

## Sicherheit

- „Als Benutzer ansehen“ ist ab Werk aus. Der Start verlangt einen Grund und dein Passwort oder eine Microsoft-Anmeldung aus den letzten zehn Minuten.
- Ansehen lassen sich nur aktive Konten mit einfachen Mitgliedsrechten, keine Administratoren, Redakteure oder Moderatoren.
- Nachrichten, Profil, Sicherheit, Rechnungen und private Dateien des Mitglieds bleiben gesperrt, ebenso die Verwaltung, alle Formulare und `update.php`. Auch die Datenbank lehnt in der Ansicht jede Änderung ab.
- Jeder Aufruf steht im Protokoll, bevor die Seite erscheint. Lässt er sich nicht speichern, gibt es keine Ausgabe.
- Ansichten speichern Suchbegriffe bei Benutzern, Kommentaren, Bestellungen und Rechnungen nicht, weil sie Personendaten enthalten können.

Alle Änderungen aus 4.5.0 bis 4.5.3 und 4.4.x stehen im Changelog.
