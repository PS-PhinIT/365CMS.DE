# 365CMS – Release-Pakete 4.6.1

Stand 02.01.2027, Datenbankschema `v37`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.6. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

1. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen. Von 4.5.0 oder älter aus vorher eigene Dateien sichern, siehe unten.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v37`).
4. Nur beim Update von 4.3.x: *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

## Hinweise zu 4.6.1

- Schema v37 mit vier neuen Tabellen und einer neuen Spalte bei Beiträgen, Seiten, eigenen Einträgen und Kategorien. Vorhandene Inhalte bleiben unverändert. Lege vorher ein Backup an und führe danach das Datenbank-Update aus.
- Ab Werk gibt es keine Zugriffsregel und keine Bereiche, und außer Administratoren öffnet keine Rolle Beiträge und Seiten in der Verwaltung. Ohne dein Zutun bleibt alles Veröffentlichte öffentlich.
- Seiten mit einem Termin in der Zukunft verschwinden nach dem Update bis zu diesem Termin von der Website. Der Updater nennt ihre Zahl, zugeordnete Seiten wie Impressum oder Kontakt einzeln. Soll eine Seite gleich sichtbar sein, setze sie auf Entwurf und veröffentliche sie neu.
- Mitglieder ohne laufendes Abo laden Downloads für Mitglieder nicht mehr herunter. In der Karenz nach einer fehlgeschlagenen Abbuchung bleibt der Zugang bestehen.
- Zugriffsregeln schützen den Text, nicht die Dateien: Bilder und Dokumente im Medienordner bleiben über ihre Adresse abrufbar. Vertrauliche Dateien gehören in einen Download mit Zugriffsstufe.
- Titel, Auszug und Bild eines gesperrten Inhalts bleiben öffentlich. Soll ihn niemand bemerken, setze zusätzlich den Status „Privat“.
- Eigene Themes und Plugins können Inhalte selbst aus der Datenbank lesen und gesperrten Text zeigen. Sieh dir nach der ersten Regel Startseite, Archive und Suche als Gast an und prüfe den Abschnitt „Erweiterungen mit eigenem Zugriff“ unter den Zugriffsregeln.
- Baue den Suchindex unter *Werkzeuge → Suchindex* neu auf, sobald du Zugriffsregeln benutzt. Die Seite zeigt dann „Neuaufbau nötig“; gesperrter Text bleibt auch bis dahin aus den Treffern heraus.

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

- Zugriffsregeln: Unter *Bausteine → Zugriffsregeln* legst du fest, wer Beiträge, Seiten und eigene Einträge ganz lesen darf, zum Beispiel Angemeldete, eine Rolle, eine Gruppe oder ein Paket. Vorlagen füllen das Formular, und jede Regel nennt ihre Wirkung in einem Satz.
- Eine Regel gilt für einen einzelnen Inhalt, eine Kategorie samt Unterkategorien oder einen ganzen Inhaltstyp. Die Karte „Zugriff“ im Editor zeigt, welche Regel gilt, woher sie kommt und was Gäste sehen.
- Wer keinen Zugang hat, sieht Titel, Auszug, Bild und einen Hinweis mit Knopf. Nach der Anmeldung geht es beim selben Inhalt weiter, Karten und Listen tragen das Kennzeichen „Für Mitglieder“.
- Auch einzelne Blöcke lassen sich nur bestimmten Personen zeigen oder für sie ausblenden. Ein Schloss am Block nennt die Regel.
- Private Inhalte mit einer Regel stehen für Berechtigte jetzt auch in Listen, Archiven und der Suche. Alle anderen finden sie nicht.
- Die Listen nennen den Zugriff im Statusfeld, filtern danach und setzen ihn für mehrere Inhalte auf einmal.
- Die Vorschau zeigt auf Wunsch, was ein Gast oder eine Person mit Zugang sieht. Ein zweites Konto brauchst du dafür nicht.
- Import und Export nehmen Zugriffsregeln mit. Fehlt eine Regel auf der anderen Website, kommt der Inhalt dort als Entwurf an.
- Arbeiten in der Verwaltung ohne Administratorrolle: Das neue Recht „Beiträge und Seiten in der Verwaltung öffnen“ gibt einer Rolle Zugang zu Beiträgen, Seiten, Kalender, Übersetzungen und Papierkorb, soweit sie die passenden Rechte hat.
- Bereiche für Rollen: Unter *Benutzer → Rollen & Rechte → Bereiche* bestimmst du je Inhaltstyp, welche Kategorien, Aktionen, Sprachen und Felder eine Rolle bearbeiten darf. Für Ressort, Übersetzung und SEO gibt es Vorlagen.
- „Rechte prüfen“ zeigt für eine Rolle oder ein Konto, was an einem Inhalt erlaubt ist und warum. Im Editor nennt „Warum?“ die Regel hinter einem gesperrten Feld.
- Eigene Felder haben das Häkchen „Im Teaser zeigen“.
- Das Audit-Protokoll zeigt zu Änderungen den Stand vorher und nachher.
- Für Entwickler: Helfer `cms_content_access()`, `cms_content_access_rows()`, `cms_content_access_sql()`, `cms_content_access_list_sql()`, `cms_content_access_notice()` und `cms_content_access_badge()`, dazu die Filter `cms_content_access_decision` und `cms_content_field_groups`. Die öffentliche API nennt auf Websites mit Regeln unter `access`, ob ein Inhalt ganz oder als Teaser vorliegt.

## Geändert

- Seiten mit einem Termin in der Zukunft erscheinen erst dann, auch in Suche, Sitemap, Tabellen und als zugeordnete Rechtstexte. Seitenliste und Redaktionskalender zeigen sie als geplant.
- Veröffentlichst du einen Seitenentwurf, erscheint die Seite sofort, auch wenn noch ein künftiger Termin eingetragen war.
- Geplante Inhalte erscheinen zum Termin sofort in Übersichten und Sitemap, ohne auf den Cron zu warten.
- Downloads für Mitglieder folgen jetzt derselben Karenz wie die Limits: Schlägt eine Abbuchung fehl, bleiben sie bis zum Ende der Karenz offen.
- Ein Paket lässt sich nicht löschen, solange ein Download oder eine Zugriffsregel es verlangt, eine Gruppe nicht, solange eine Regel sie nennt. Die Meldung nennt die Stellen.
- Beim Verschieben und Löschen einer Kategorie siehst du, welche Rollen und wie viele Inhalte das betrifft.
- Rückgängig im Block-Editor nimmt auch Änderungen an Zusatzangaben eines Blocks zurück.
- Das Theme „Meridian CMS Default“ hat Version 1.3.6.
- Für Entwickler: Öffentliche Lesemethoden des Kerns, zum Beispiel von `PageManager`, liefern gesperrte Inhalte ohne Text.

## Behoben

- Downloads für Mitglieder blieben nach dem Ende, der Erstattung oder der Pause eines Abos abrufbar.
- Beiträge mit künftigem Termin nahmen schon vorher Kommentare an.
- Auf MySQL 8 lud die Startseite bei sehr vielen Beiträgen langsam.
- Zwei gleichzeitige Prüfungen auf Updates schrieben einen Fehler ins Protokoll.

## Sicherheit

- Gesperrter Text steht weder im Quelltext noch in Suche, Feed, Sitemap, API, PDF, Tabellen oder Newsletter. Auch die Zahl der Treffer verrät ihn nicht.
- Im Zweifel bleibt ein Inhalt gesperrt, zum Beispiel wenn eine Regel fehlt oder sich nicht lesen lässt.
- Für mehr Personen öffnen darf einen Inhalt nur, wer ihn veröffentlichen darf, mit Freigabestufen nur, wer Zugriffsregeln verwaltet. Vorher zeigt die Regelseite, wie viele Inhalte das betrifft.
- Bereiche gelten auf allen Wegen: in Editoren, Listen, Sammelaktionen, Freigaben, Release-Paketen, Übersetzungen und Papierkorb. Inhalte außerhalb des Bereichs verhalten sich, als gäbe es sie nicht.
- Alte und englische Adressen verraten Gästen nicht mehr die neue Adresse privater, geplanter oder zurückgezogener Inhalte.
- Unter *Zugriffsregeln* steht, welche Themes und Plugins Inhalte an den Regeln vorbei lesen.

Alle Änderungen aus 4.5.x und 4.4.x stehen im Changelog.
