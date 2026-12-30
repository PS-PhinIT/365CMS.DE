# 365CMS – Release-Pakete 4.4.5

Stand 30.12.2026, Datenbankschema `v30`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.2. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

Von 4.4.0 oder neuer genügen die Schritte 1 und 2. Schritte 3 und 4 und die Hinweise darunter gelten beim Update von 4.3.x.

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
- Beitrags-Tags und SEO-Audit: Suche und Seiten, im SEO-Audit zusätzlich ein Filter nach Bewertung.
- Fehlerberichte aus dem Adminbereich werden nach 90 Tagen gelöscht (*Datenaufbewahrung → Fehlerberichte*).
- Selbstauskunft: Liste der eigenen hochgeladenen Dateien.

## Geändert
- Benutzergruppen: Der Dialog lädt die Mitglieder seitenweise und findet weitere Benutzer über eine Suche. Gespeichert werden nur die Änderungen.
- Wissensdatenbank, Analyse, Meta-Daten, Schema und Inhaltsänderungen laden bei vielen Inhalten deutlich schneller.
- Theme `cms-default` 1.3.2: weiße Schrift auf Schaltflächen steht auf einem dunkleren Akzent.

## Entfernt
- Ungenutzter Code: ein altes Analyse-Modul, zwei alte Ansichten für DSGVO-Anträge sowie Methoden, Variablen und Konstanten ohne Verwendung.

## Behoben
- Benutzergruppen mit sehr vielen Mitgliedern: Beim Speichern gingen Mitglieder verloren, wenn das Formular mehr Felder enthielt als PHP annimmt (`max_input_vars`, meist 1.000).
- *Analyse*: Die Absprungrate lag unabhängig von den Besuchen nahe null.
- Slug-Felder bei Gruppen, Feed-Kategorien und Newsletter prüften Eingaben im Browser nicht, weil aktuelle Browser das Muster als ungültig verwarfen.
- Barrierefreiheit im Adminbereich: Tabellenspalten für Auswahl und Aktionen haben eine Bezeichnung für Screenreader. Warnhinweise und Uhrzeiten im Redaktionskalender sind besser lesbar.

## Sicherheit
- Die PHP-Version steht nicht mehr in den Antworten (`X-Powered-By`), auch unter nginx.

Alle Änderungen aus 4.4.0 bis 4.4.4 stehen im Changelog.
