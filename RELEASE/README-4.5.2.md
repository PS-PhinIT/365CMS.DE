# 365CMS – Release-Pakete 4.5.2

Stand 01.01.2027, Datenbankschema `v33`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.5. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

1. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen. Von 4.5.0 oder älter aus vorher eigene Dateien sichern, siehe unten.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v33`).
4. Nur beim Update von 4.3.x: *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

## Hinweise zu 4.5.2

- Schema v33 mit drei neuen Tabellen. Lege vorher ein Backup an und führe danach das Datenbank-Update aus.
- Von 4.5.1 aus bleiben eigene Dateien und Ordner beim Update erhalten. Kommst du von einer älteren Version, sichere sie vorher, auch `DOC` im Hauptverzeichnis.
- Bindet dein Theme eine eigene Cookie-Vorlage ein, sieh dir die Seite nach dem Update einmal mit und ohne Banner an.
- Trage im Cookie-Manager die Dauer deiner Dienste ein und ergänze englische Texte, falls deine Website Englisch anbietet.
- Schaltest du die Download-Seite aus, prüfe feste Links auf `/downloads` in eigenen Themes. Das CMS entfernt sie nur aus Menüs und eigenen Ausgaben.
- „Nur Angemeldete“ gilt für die Seiten, nicht für die Dateien. Wer die Adresse einer Datei kennt, lädt sie weiter, solange der Zugriff des Downloads das erlaubt.

Von 4.5.0 aus gelten zusätzlich die Hinweise zu 4.5.1 im Changelog, von 4.4.x aus auch die zu 4.5.0.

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

- Upload-Seite: Besucher können dir unter `/upload` und `/en/upload` Dateien schicken, mit Konto, mit Passwort, mit Einladungslink oder offen für alle. Nach dem Update ist sie aus; du schaltest sie in der Verwaltung unter „Upload-Seite“ ein.
- Upload-Seite: Du legst Dateiarten, Größen, Anzahl, Einsendungen je Stunde und den Gesamtspeicher fest. Ab Werk sind Bilder und Dokumente erlaubt.
- Große Dateien kommen in Teilstücken an und lassen sich nach einer Unterbrechung fortsetzen. Die Seite funktioniert auch ohne JavaScript, je nach Server dann mit kleineren Grenzen.
- Einladungslinks haben ein Ablaufdatum, eine Höchstzahl an Einsendungen und auf Wunsch eigene Grenzen. Du kannst sie per E-Mail senden und jederzeit widerrufen.
- Neue Seite „Eingegangene Dateien“: Du siehst Einsendungen mit Absender, Nachricht und Vorschau und übernimmst sie in die Medienverwaltung oder als Download-Entwurf. Menü und Dashboard zeigen neue Einsendungen, ausgewählte Konten bekommen höchstens alle 15 Minuten eine Meldung.
- Die Auskunft nach DSGVO enthält eigene Einsendungen und Einladungen. Nicht bearbeitete Einsendungen löscht das CMS nach 90 Tagen, die Frist ist einstellbar.
- Neue Seite „Cookies und Dienste“ unter `/cookies` und `/en/cookies`: Sie nennt zu jedem Cookie Zweck, Herkunft, Dauer und ob es nötig ist. Die Cookies des CMS stehen von selbst darin.
- Cookie-Manager: Vorschau der Seite je Zustand, eigene Felder für englische Texte und für die Dauer. Er warnt bei fehlenden Angaben, bei freiwilligen Diensten ohne Banner und wenn die letzte Suche älter als 90 Tage ist.
- *Downloads → Einstellungen*: Die öffentliche Download-Seite lässt sich ausschalten oder auf Angemeldete beschränken. Downloads in Beiträgen und Seiten funktionieren weiter.
- Drei neue Rechte: `uploads.inbox`, `uploads.invite` und `uploads.settings`. Nach dem Update hat sie nur die Rolle Administrator.
- Für Entwickler: Filter `cms_cookie_entries` und `cms_public_upload_scan`, Hooks `cms_public_upload_received` und `cms_download_page_changed`. Themes können die Vorlagen der Upload-Seite ersetzen.

## Geändert

- `/cookie-einstellungen` leitet auf `/cookies` um. Liegt dort schon eine eigene Seite oder Weiterleitung, bleibt sie, die Cookie-Seite behält ihre alte Adresse, und der Cookie-Manager sagt es dir.
- Der Seitenfuß des Standard-Themes verlinkt „Cookies und Dienste“ immer, auch ohne Cookie-Banner.
- „Einwilligung widerrufen“ und „Ablehnen“ löschen die eingetragenen Cookies der freiwilligen Dienste sofort, soweit der Browser das zulässt.
- Die Nummer der Matomo-Website und interne Kürzel stehen nicht mehr auf der öffentlichen Cookie-Seite.
- Der Broken Link Checker meldet Links auf eine ausgeschaltete Download-Seite und schlägt, wenn möglich, die Datei selbst vor.

## Behoben

- Die Cookie-Seite antwortete mit 404, wenn das Modul „Recht“ aus war.
- Ohne Cookie-Banner zeigten Themes mit eigener Vorlage Knöpfe, die nichts bewirkten, und blieben bei „wird geladen“ stehen.
- Suchmaschinen konnten für die Cookie-Seite CSS statt einer Beschreibung bekommen.
- Die englische Cookie-Seite zeigte den Text zu Matomo auf Deutsch, und `/en/cookie-settings` führte ins Leere.
- Die Rollenverwaltung nannte zwei Rechte auf Englisch. Sie heißen jetzt „Medien verwalten“ und „Downloads verwalten“.

## Sicherheit

- Eingesandte Dateien liegen im privaten Speicher und sind erst nach der Übernahme abrufbar. Aus übernommenen JPG-, PNG- und WebP-Bildern entfernt das CMS Standort und Kameradaten.
- Programme, Skripte, HTML, SVG, XML und Office-Dateien mit Makros nimmt die Upload-Seite nie an, auch nicht über eigene Endungen.
- Einen Virenscanner bringt das CMS nicht mit. Ein Plugin kann Dateien prüfen; ohne Plugin weist der Eingang darauf hin.

Alle Änderungen aus 4.5.1, 4.5.0 und 4.4.x stehen im Changelog.
