# 365CMS – Release-Pakete 4.5.1

Stand 01.01.2027, Datenbankschema `v32`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.4. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

1. Eigene Dateien sichern, siehe unten. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v32`).
4. Nur beim Update von 4.3.x: *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

## Hinweise zu 4.5.1

- Das Update ersetzt die `.htaccess`. Weicht deine ab, bleibt sie als `.htaccess.bak-<Version>` liegen. Eigene Regeln bitte in die neue Datei übernehmen, danach Server- und CDN-Cache leeren.

Dieses Update führt noch der Updater der installierten Version aus. Sichere vorher eigene `data/`, `vendor/`, `README.md`, `CHANGELOG.md`, `default.php`, `media-proxy.php` und `update.json` im CMS-Verzeichnis und eigene Dateien in Ordnern des CMS wie `assets/`. Von 4.3.11 oder älter aus sichere auch den Ordner `DOC`, bis 4.3.5 alles Eigene im CMS-Verzeichnis.

- Schema v32 ergänzt nur: sieben Tabellen für Notizen, Freigabestufen und Release-Pakete.
- Freigabestufen und Release-Pakete sind nach dem Update leer; ohne sie bleibt alles wie in 4.5.0.
- Landingpage: Alte Vorgabetexte verschwinden einmalig, wenn sie unverändert sind. *Landingpage → Leeren* holt die Sicherung zurück.
- Offene Editoren vor dem Update speichern und danach neu laden.
- Zurück auf 4.5.0: Die alte Version läuft mit dem neuen Schema, geplante Pakete erscheinen dort nicht.

Von 4.4.x aus gelten zusätzlich die Hinweise zu 4.5.0 im Changelog.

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
- Notizen und Aufgaben: Im Beitrags-, Seiten-, Eintrags- und Übersetzungseditor lassen sich Notizen am ganzen Inhalt oder an einem Block hinterlassen, beantworten und abhaken. Mit zuständiger Person und Frist wird daraus eine Aufgabe. Mitteilung und Mail gehen nur mit „Benachrichtigen“ hinaus. Besucher sehen Notizen nie.
- Mehrstufige Freigabe: Je Inhaltstyp lassen sich bis zu fünf Stufen mit Rollen und Zahl der Freigaben einrichten. Wer den Inhalt verfasst, eingereicht oder bearbeitet hat, gibt ihn nicht frei. Ändert ihn jemand nach einer Freigabe, beginnt sie wieder bei Stufe 1. Admins können im Notfall mit Begründung veröffentlichen, überfällige Freigaben meldet ein Alarm. Den Status „Privat“ gibt es mit Stufen nicht.
- Neue Seite *Inhalte → Freigaben und Aufgaben*: eingereichte Inhalte, eigene Einreichungen, Aufgaben und Erwähnungen an einem Ort. Prüfende sehen dort auch ohne Adminrolle Unterschiede und Vorschau, geben frei oder zurück und beantworten Notizen. Mitteilungen und Mails führen sie direkt dorthin. Menü und Dashboard nennen, was auf dich wartet.
- Release-Pakete: Mehrere Beiträge, Seiten, Einträge und Übersetzungen erscheinen zum selben Zeitpunkt oder werden zusammen zurückgezogen. Vorher zeigt das Paket, was noch im Weg steht. Scheitert ein Inhalt, erscheint nichts aus dem Paket. Solange ein Inhalt in einem offenen Paket steht, lässt er sich nicht einzeln veröffentlichen.
- Release-Pakete mit Termin: Sie erscheinen beim nächsten freien Cron-Lauf nach dem Termin, mit den Rechten des Kontos, das ihn gesetzt hat. Änderst du einen Inhalt nach der Planung, erscheint das Paket erst, wenn du es neu planst. Erscheint es nicht, meldet das ein Alarm. Der Redaktionskalender zeigt geplante Pakete.
- Release-Pakete zurücknehmen: 30 Tage lang und immer als Ganzes, solange danach niemand die Inhalte geändert hat. Die neuen Texte bleiben als Arbeitsfassung oder Entwurf erhalten.
- Mediathek: Wird eine Datei noch verwendet, auch nur in einer Arbeitsfassung, nennt die Rückfrage vor dem Papierkorb die Fundorte. Das gilt auch für Ordner und mehrere Dateien.
- Blockvorlagen: „Verwendet in“ zählt auch Downloads.
- Die Selbstauskunft enthält eigene Notizen, Aufgaben, Erwähnungen, Freigaben und Release-Pakete.
- Drei neue Rechte: `content.review`, `content.releases` und `content.approve_emergency`. Admins haben alle, Redakteure die ersten beiden.
- *SEO → Broken Link Checker* prüft auch Beschreibungen von Kategorien und Schlagwörtern in allen Sprachen, öffentliche Autorenprofile, Formulare, Einstellungen des aktiven Themes, Vorlagen von Hub-Sites und die Website des Sponsors.
- Archivlinks werden samt Sprache und Seitenzahl geprüft, zum Beispiel `/blog?page=9`. Autorenseiten, Formulare, Download-Kategorien und Download-Dateien werden nachgeschlagen, statt immer als in Ordnung zu gelten.
- Fehlerhafte Slugs: Heißt genau ein Inhalt fast gleich, schlägt der Prüfer dessen Adresse vor. Links auf frühere Adressen erscheinen unter „Umgezogen“, Links mit falscher Sprache, falschem Archivpfad oder falschem Datum im neuen Reiter „Abweichend“. Der Vorschlag ist eingetragen, geändert wird erst nach deiner Bestätigung.
- Die Seite zeigt Fortschritt, geprüfte Inhalte je Quelle, letzten vollständigen Durchgang, letzten Fehler und übersprungene Inhalte. Sie warnt, wenn die Prüfung ausgeschaltet ist oder nicht vorankommt.
- Falsch geschriebene Adressen wie `www.example.com` ohne Protokoll davor erscheinen als defekt, Adressen ohne `/` am Anfang als nicht prüfbar.
- Hooks nach dem Speichern oder Löschen: `cms_after_site_table_save`, `cms_site_table_deleted`, `cms_hub_templates_saved`, `cms_menu_items_changed`, `cms_landing_changed`, `cms_redirects_changed`, `cms_after_term_save`, `cms_term_deleted` und `cms_after_profile_save`.
- *System → Updates* zeigt unter „Eigene Dateien“, welche eigenen Ordner und Dateien im CMS-Verzeichnis ein Update stehen lässt und was frühere Updates gesichert haben.
- Mehrfachauswahl in mehr als 30 Listen der Verwaltung: mehrere Einträge ankreuzen und gemeinsam löschen, aktivieren, deaktivieren oder duplizieren, je nach Liste. Dazu gehören Plugins, Themes, Broken Link Checker, Weiterleitungen, Tabellen, Hub-Sites, Formulare, Wissensdatenbank, Blockvorlagen, Backups, Firewall, Webhooks und Bestellungen. Vor dem Löschen nennt eine Rückfrage Anzahl und Namen. Klappt ein Eintrag nicht, laufen die übrigen weiter, und die Meldung nennt den Grund.
- Broken Link Checker: „Vorschlag übernehmen“ ersetzt mehrere defekte Adressen auf einmal. Vorher siehst du alte und neue Adresse und die Zahl der Fundstellen.
- *Updates*: Mehrere Plugins lassen sich nacheinander in einem Schritt aktualisieren.
- Newsletter: „Kampagne aus Beiträgen“ legt aus fertigen Vorlagen einen Entwurf an: Beiträge der letzten 24 Stunden, 72 Stunden oder Woche, nach Kategorie oder Schlagwort, Rückblick auf den letzten Monat, seit der letzten Kampagne, meistgelesene, aktualisierte, einzelne Beiträge, eigener Zeitraum und Ankündigung. Die Beiträge siehst du vorher und kannst einzelne abwählen. Auf Wunsch wird die Liste erst beim Versand bestimmt.
- Newsletter: fünf Layouts für Anmeldeseite, Archiv, Webansicht und Mails: Klar, Magazin, Kompakt, Brief und Kontrast. Auswahl mit Vorschau und Akzentfarbe unter *Newsletter → Einstellungen → Aussehen*, auf Wunsch je Kampagne. Nach dem Update gilt „Klar“. Versendete Ausgaben behalten ihr Aussehen, eigene Vorlagen im Theme gehen weiter vor.
- Die Kampagnenseite nennt die Größe der Mail und warnt, ab wann Gmail sie kürzt.
- *Landingpage*: „Landingpage leeren“ mit Rückfrage, Sicherung und einmaligem Zurückholen. Mehrere Karten lassen sich auf einmal löschen.
- Für Entwickler: `CMS\Http\BulkAction` als Baustein für eigene Listen, beschrieben in der Entwicklerdoku.
- Weitere Hooks: `cms_content_note_created`, `cms_content_note_resolved`, `cms_content_stage_approved`, `cms_content_approval_restarted`, `cms_release_scheduled`, `cms_release_published`, `cms_release_reverted` und `cms_release_failed`. Filter: `cms_release_preflight`, `cms_newsletter_layouts`, `cms_newsletter_digest_posts` und `cms_newsletter_digest_html`.
- Der Webhook `content.published` nennt bei Release-Paketen den Vorgang im Feld `operation`.

## Geändert
- „Kein defekter Link“ steht im Broken Link Checker nur noch da, wenn das Ergebnis vollständig ist. Ungeprüfte fremde, auffällige, nicht prüfbare und ignorierte Ziele sowie offene 404-Adressen werden mit Zahl genannt.
- Änderungen an Tabellen, Menüs, Startseite, Weiterleitungen, Kategorien, Schlagwörtern, Profilen, Formularen und Theme-Einstellungen werden direkt nach dem Speichern erfasst. Verschwindet eine Seite, bewertet der nächste stündliche Lauf die Links dorthin neu.
- Der Prüfer folgt Weiterleitungen bis zum Ziel und meldet Links, die im Leeren oder im Kreis enden. Links auf Seiten ausgeschalteter Module gelten als defekt.
- „Ersetzen“ ändert nur noch die Adresse selbst, behält bei eigenen Links die Abfrage (`?betreff=x`) und lässt Beispielcode und HTML-Kommentare in Ruhe. `mailto:`-Adressen sind erlaubt.
- Der Filter `cms_link_is_reachable` nimmt auch einen Grund als Text an, wenn ein Ziel fehlt.
- *Landingpage*: Kein Feld ist mehr vorausgefüllt, der Standard steht als Hinweis darunter. Alte Werbetexte, Karten, Links und Farbvorgaben entfernt das Datenbank-Update einmal, wenn sie unverändert sind, und sichert sie vorher. Eigene Inhalte bleiben. Ohne Karten zeigt die Landingpage die neuesten Beiträge.
- Die Installation schlägt keinen Website-Namen mehr vor und legt keine Beispielkarten an.
- Benutzer, Kommentare und Feeds fragen vor dem Sammellöschen auch ohne JavaScript nach, auf einer Seite mit Anzahl und Namen. Filter und Seite der Liste bleiben erhalten.
- Öffnen, Speichern und Veröffentlichen im Editor brauchen bei mehreren Inhaltsarten weniger Datenbankabfragen.
- *Webserver & .htaccess* und das Sicherheits-Audit melden unter LiteSpeed eine veraltete `.htaccess`.

## Behoben
- LiteSpeed, zum Beispiel bei Hostinger: Der Server sendete eine falsche Kopfzeile `setifempty`, und Styles, Skripten und Bildern fehlten Sicherheits-Header.
- Apache mit mod_php sendete Sicherheits-Header doppelt. Nach dem Neuladen einer zwischengespeicherten Seite konnte der Browser Skripte und Styles blockieren.
- Auf dem Handy ragte die Seitennavigation der Listen in der Verwaltung über den Rand.
- Ein Deadlock in der Datenbank beim Speichern der Ablaufdaten konnte eine Veröffentlichung unvollständig lassen.
- Wurde ein eigener Eintrag oder ein Eintrag der Wissensdatenbank endgültig gelöscht, während er im Editor offen war, gingen die Eingaben beim Speichern verloren. Sie bleiben jetzt im Formular und lassen sich neu anlegen.
- Editor: Spalten in Blockvorlagen und im Mitgliederprofil wurden beim Öffnen zu Absätzen. Beim Einfügen gingen Blöcke fehlender Plugins in Spalten ohne Hinweis verloren; ihr Text bleibt jetzt, und die Meldung zählt sie.
- Benutzer: „Dauerhaft löschen“ für mehrere Konten tat nach der Rückfrage nichts.
- Bilder in Newslettern und Webmail über `/media-file` bleiben auch nach einer 304-Antwort ladbar.
- Newsletter: Ein gleichzeitiger Cron-Lauf setzte eine von Hand gestartete Kampagne auf Entwurf zurück, und ein Stopp während des Starts wirkte nicht.
- Newsletter: Themen mit einer Zahl als Schlüssel führten auf der Anmeldeseite zu Fehler 500.
- Der Broken Link Checker zeigte dauerhaft keine defekten Links, wenn ein einzelner Inhalt den Lauf abbrach, etwa ein alter Dateilink mit Umlauten in früherer Kodierung. Solche Inhalte werden jetzt übersprungen und mit Link zum Editor genannt.
- Auf großen Websites erschienen defekte eigene Links erst nach dem letzten Inhalt. Sie erscheinen jetzt schon während des ersten Durchgangs; nach einem Abbruch geht es an derselben Stelle weiter.
- Ein fehlerhaftes Plugin machte fast alle eigenen Links „nicht prüfbar“. Der Cron meldete erreichbare Plugin-Seiten als defekt.
- Links in altem HTML ohne Anführungszeichen, in älteren Schaltflächen-Blöcken, Bildquellen, Versionslisten, Einbettungen und Galerien fehlten.
- Viele Links auf denselben fremden Server hielten die übrigen Adressen auf. Fremde Server, die nur auf die Kurzabfrage nicht antworten, galten als ausgefallen.
- „Ersetzen“ konnte ein großes eingebettetes Bild aus einem alten Text löschen.
- Mit MySQL 8 antworteten *Tabellen*, *Hub-Sites*, *Weiterleitungen* und *Übersetzungen* mit Fehler 500, wenn eine einzige Tabelle beschädigte Einstellungen hatte.
- Wissensdatenbank: Fehlende Papierkorb-Spalten werden bei der Aktualisierung einzeln nachgetragen.
- Tabellen zeigten bei Spalten ohne Überschrift die Platzhalter „Spalte 1“, „Spalte 2“ und so weiter auf der Website. Sie erscheinen nicht mehr. Hat keine Spalte eine Überschrift, entfällt die Kopfzeile.
- Mails: Die Nur-Text-Fassung enthielt keine Linkadressen, auch nicht die zum Abmelden.
- Auf Hub-Domains und anderen Zusatzdomains fehlten Styles, Skripte, Bilder oder die Suche: auf eingetragenen Hub-Domains bei eingeschaltetem „Stylesheets verkleinern“, auf allen übrigen Domains immer. Die Seite lädt ihre Dateien jetzt von der aufgerufenen Domain. Auch die Administration lässt sich dort bedienen; ihre Links und „Abmelden“ bleiben auf dieser Domain.
- Eine Hub-Domain gilt mit und ohne `www.`. Bisher zeigte `www.beispiel.de` die Startseite, wenn nur `beispiel.de` eingetragen war.
- Updates löschen keine eigenen Dateien mehr. Eigene Einträge im CMS-Verzeichnis bleiben, auch `data/`, `vendor/`, `README.md` und `CHANGELOG.md`. Eigene oder geänderte Dateien in Ordnern des CMS und in mitgelieferten Plugins und Themes liegen danach in `backups/update-dateien/`. Das gilt für Updates, die von 4.5.1 oder neuer ausgehen.
- „Dokumentation laden“ ersetzt nicht mehr den ganzen Ordner `DOC`. Eigene Dateien bleiben, geänderte Dokumente werden vorher gesichert.
- `update-recover.php --forward` verwarf angepasste Einstiegsdateien wie `index.php`. Sie werden jetzt gesichert.
- Newsletter: Das Standard-Thema stand doppelt in der öffentlichen Auswahl, wenn es nicht genau dem Schlüssel eines Themas entsprach. Es wird jetzt aus den angelegten Themen gewählt. Wer sich unter dem doppelten Eintrag angemeldet hat, wird dem richtigen Thema zugeordnet und bekommt dessen Kampagnen.

## Sicherheit
- Nach dem Löschen eines Kontos blieben Anzeigename und Links aus dem Profil in den Tabellen der Link-Prüfung stehen. Sie verschwinden jetzt sofort.

Alle Änderungen aus 4.5.0 und 4.4.x stehen im Changelog.
