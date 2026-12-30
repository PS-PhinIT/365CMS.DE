# 365CMS – Release-Pakete 4.4.2

Stand 30.12.2026, Datenbankschema `v30`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.1. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

Von 4.4.0 oder 4.4.1 genügen die Schritte 1 und 2. Schritte 3 und 4 und die Hinweise darunter gelten beim Update von 4.3.x.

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
- *SEO → Analysen*: Google Consent Mode v2. GA4 und Tag Manager erfahren, welchen Kategorien ein Besucher zugestimmt hat. Vor der Einwilligung geht weiterhin nichts an Google.
- *Inhaltstypen → Strukturierte Daten*: Einträge als Standort, Termin, Stelle oder Produkt für Suchmaschinen auszeichnen. Die Angaben kommen aus eigenen Feldern oder festen Werten; der Editor zeigt, was fehlt. Filter `cms_entry_schema`.
- *SEO → Interne Links*: Inhalte, auf die nichts verlinkt, mit passenden Textstellen in anderen Inhalten.
- Editoren von Beiträgen, Seiten und Einträgen: Karte *Passende interne Links* mit Vorschlägen zum Text. Die Suche läuft auf dem eigenen Server.
- *Übersetzungen → Fachglossar*: feste Übersetzungen und Namen, die unübersetzt bleiben, für Übersetzungsdienst und KI-Übersetzung. Import und Export als CSV.
- *Übersetzungen → Übersetzungsbüros (XLIFF)*: Texte als XLIFF 1.2 ausgeben und übersetzt wieder einlesen. Neue Fassungen werden Entwürfe, öffentliche Texte ersetzt der Import nur auf Wunsch.

## Geändert
- Tag Manager: Erlaubt ein Besucher nur *Marketing*, bleibt die Statistik im Container verweigert. Wer das nicht will, schaltet *Google Consent Mode v2* unter *SEO → Analysen* ab.

Alle Änderungen aus 4.4.0 und 4.4.1 stehen im Changelog.
