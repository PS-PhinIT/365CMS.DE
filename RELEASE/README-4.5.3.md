# 365CMS – Release-Pakete 4.5.3

Stand 01.01.2027, Datenbankschema `v34`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.5. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

1. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen. Von 4.5.0 oder älter aus vorher eigene Dateien sichern, siehe unten.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v34`).
4. Nur beim Update von 4.3.x: *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

## Hinweise zu 4.5.3

- Schema v34 mit fünf neuen Tabellen und drei Spalten. Lege vorher ein Backup an und führe danach das Datenbank-Update aus; bei mehr als 5.000 Downloads gibt es die neuen Bildfunktionen erst danach.
- Vorhandene Downloads behalten nach dem Update ihr Aussehen, bis auf die berichtigten Abstände. Alle Bilder kann jeder sehen, auch bei Downloads nur für Mitglieder.
- Hast du Bilder schon auf WebP umgestellt, starte in den Medienwerkzeugen einmal „Verwendungsindex neu aufbauen“.
- Eigene Vorlagen für Downloads laufen weiter. Die Galerie zeigen sie erst, wenn dein Theme sie einbaut.
- Für den Abgleich muss dein Server `api.github.com` und `raw.githubusercontent.com` erreichen. Hast du externe Zieldomains eingeschränkt, ergänze `github.com`. Der automatische Abgleich braucht einen eingerichteten Cron.
- Verbindest du Repositorys, nenne GitHub in deiner Datenschutzerklärung und prüfe die Lizenz. Bei Repositorys anderer ist „nur melden“ die sichere Wahl.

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

- Downloads haben jetzt ein Download-Bild mit Vorschau. Du wählst es aus den Medien oder lädst es hoch, mit Alternativtext auf Deutsch und Englisch.
- Bis zu 20 Screenshots je Download, mit Reihenfolge und Bildunterschrift. Die Einzelseite zeigt sie als Galerie, auch mit der Tastatur und ohne JavaScript.
- Kategorien können ein Bild haben. Es gilt für ihre Downloads ohne eigenes Bild.
- *Downloads → Einstellungen*: Mit „Bilder auf Karten“ zeigen Karten und Übersicht Bilder statt Dateisymbole. Der Schalter ist ab Werk aus.
- Neuer Reiter *Downloads → GitHub*: Du verbindest eine Kategorie mit einem öffentlichen Repository. Aus Ordnern und Dateien werden einzelne Downloads, oder das ganze Repository wird ein Download. Die Dateien bleiben bei GitHub.
- Bis zu 200 Ordner und Dateien wählst du auf einmal aus, mit Suche und Filter. Vor dem Anlegen prüfst du Titel, Zugriff und Link in einer Vorschau.
- Ein Projekt kann seinen Releases folgen: Neue Releases kommen als Versionen mit Datum und Änderungen dazu.
- „Jetzt abgleichen“ zeigt in einem Bericht, was neu, geändert, umbenannt oder verschwunden ist. Täglich oder wöchentlich läuft der Abgleich erst, wenn du ihn einschaltest und die Warnung bestätigst.
- Was du selbst geändert hast, überschreibt der Abgleich nicht. Der Editor kennzeichnet diese Felder und gibt sie auf Wunsch wieder an GitHub zurück.
- Fehlt ein Ordner oder eine Datei bei GitHub länger als zwölf Stunden, kommt der Download beim nächsten Abgleich ins Archiv. Gelöscht wird nichts, und fehlen viele auf einmal, fragt das CMS erst nach.
- Bilder aus dem Repository lassen sich einzeln als Download-Bild oder Screenshot auf den eigenen Server übernehmen.
- Downloads aus GitHub nennen auf der Website Quelle, Stand und Version.
- Drei neue Alarme: Eine Verbindung wartet auf deine Antwort, ein Repository ist nicht erreichbar, oder GitHub lehnt den Zugangsschlüssel ab.
- Die Auskunft nach DSGVO enthält eigene Screenshots, GitHub-Verbindungen und Abgleiche. Berichte löscht das CMS nach 90 Tagen, die Frist ist einstellbar.
- Für Entwickler: sechs neue Hooks für Download-Kategorien und den Abgleich sowie der Filter `cms_download_source_entry_input`. Vorlagen für Downloads erhalten Bilder, Screenshots und Quelle.

## Geändert

- Das Bild eines Downloads steht im Editor jetzt im eigenen Abschnitt „Bilder“ und heißt „Download-Bild“ statt „Titelbild“.
- Geteilte Links auf Downloads zeigen immer das Download-Bild oder das Kategoriebild, auch ohne englische Fassung.
- Die Medienverwaltung nennt unter „Verwendet in“ auch Screenshots und Kategoriebilder.
- Nimmt GitHub keine Abfragen mehr an, warten die Downloads und das Laden der Dokumentation gemeinsam. Die Meldung nennt die Uhrzeit.

## Behoben

- Nach der Umstellung auf WebP fehlten Bilder unter „Verwendet in“.
- In der Großansicht von Galerien fehlte das Zeichen auf dem Knopf „Nächstes Bild“.
- Im Standard-Theme waren Listen und Angaben der Downloads eingerückt und hatten falsche Abstände.
- Eine zweite Installation mit anderem Präfix in derselben Datenbank legt jetzt alle Tabellen an. Bisher fehlten ihr einige, zum Beispiel für Downloads und Formulare.

## Sicherheit

- Private Repositorys und unveröffentlichte Releases übernimmt das CMS nie, auch nicht mit einem Zugangsschlüssel, der sie lesen darf. Wird ein Repository privat, hält die Verbindung beim nächsten Abgleich an.
- Der freiwillige Zugangsschlüssel wird verschlüsselt gespeichert, nur an GitHub gesendet und nie wieder angezeigt.
- Texte von GitHub kommen nur als reiner Text auf die Website. Übernommene Bilder prüft das CMS am Inhalt, SVG lehnt es ab.
- Seitenaufrufe fragen GitHub nie ab. Bei geschützten Downloads sehen nur Besucher mit Zugriff, aus welchem Repository sie stammen.

Alle Änderungen aus 4.5.0 bis 4.5.2 und 4.4.x stehen im Changelog.
