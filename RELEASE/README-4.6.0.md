# 365CMS – Release-Pakete 4.6.0

Stand 02.01.2027, Datenbankschema `v36`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.5. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

1. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen. Von 4.5.0 oder älter aus vorher eigene Dateien sichern, siehe unten.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v36`).
4. Nur beim Update von 4.3.x: *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

## Hinweise zu 4.6.0

- Schema v36 mit vier neuen Spalten bei den Rechnungen, vorhandene Daten bleiben unverändert. Lege vorher ein Backup an und führe danach das Datenbank-Update aus; E-Rechnungen lassen sich erst danach einschalten.
- E-Rechnungen sind ab Werk aus. Ohne dein Zutun entstehen weiter einfache PDF-Rechnungen, und die Kasse fragt nichts Neues.
- Laut Fachbeiträgen gilt die Pflicht zur E-Rechnung an Geschäftskunden in Deutschland seit dem 01.01.2027 für Unternehmen mit mehr als 800.000 Euro Umsatz im Vorjahr und ab 2028 für fast alle. Für Leistungen aus 2025 und 2026 reicht demnach ein PDF, wenn es bis zum 30.06.2027 beim Kunden ist. Kläre mit deiner Steuerberatung, was für dich gilt.
- Vor dem Einschalten brauchst du einen vollständigen Absender mit Anschrift, Land und Steuernummer oder USt-IdNr. Für XRechnung kommen Ansprechpartner, Telefon und E-Mail dazu, für E-Rechnungen mit Reverse Charge deine USt-IdNr.
- Ergänze deine Datenschutzerklärung, wenn du E-Rechnungen einschaltest, denn die Kasse speichert dann weitere Angaben. Ab diesem Moment enthält die Vorlage unter *Rechtstexte* einen passenden Absatz, er ersetzt keine rechtliche Prüfung.
- Vorhandene Rechnungen bleiben, wie sie sind. Brauchst du eine davon als E-Rechnung, stornierst du sie und stellst sie neu aus.
- Die Aufbewahrungstexte nennen jetzt acht Jahre. Gespeicherte Rechtstexte ändern sich nicht von selbst; prüfe dort die Angabe „zehn Jahre“.
- Sorgst du mit eigenem CSS für die Spalten der Kasse, sieh dir die Seite nach dem Update einmal an.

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

- E-Rechnungen: Das CMS stellt Rechnungen auf Wunsch als ZUGFeRD 2.6 aus, also als PDF mit eingebetteten Rechnungsdaten. Du wählst zwischen „Aus“, „Für Geschäftskunden in Deutschland“ und „Für alle Kunden“.
- Zusätzlich lässt sich XRechnung 3.0 anbieten, das Format, das Behörden meist verlangen. Kunden wählen es in der Kasse und geben ihre Referenz oder Leitweg-ID an.
- Neue Karte „E-Rechnung“ unter *Abos → Rechnungen*: Sie zeigt, welche Angaben noch fehlen, und öffnet ein Muster. Das Muster verbraucht keine Nummer und wird weder gespeichert noch verschickt.
- Sind E-Rechnungen eingeschaltet, fragt die Kasse, ob jemand als Unternehmen oder als Privatperson bestellt. Unternehmen geben ihre Firma an, auf Wunsch auch USt-IdNr. und Referenz.
- Die Liste der Rechnungen zeigt das Format, lässt sich danach filtern und bietet das XML zum Herunterladen an. Mitglieder laden das XML ihrer eigenen Rechnungen im Mitgliederbereich.
- Mit „Empfänger und Format ändern“ passt du vor dem Erstellen Anschrift, Kundentyp, USt-IdNr., Referenz und Format an. Das gilt nur für diese eine Rechnung, die Bestellung bleibt unverändert.
- „Stornieren und neu ausstellen“ ersetzt eine Rechnung in einem Schritt, zum Beispiel ein PDF durch eine E-Rechnung. Fehlt für die neue Rechnung eine Angabe, wird nichts storniert.
- Eine einzelne E-Rechnung geht auch, wenn die Einstellung auf „Aus“ steht.
- Fehlt eine Angabe, entsteht keine Rechnung und keine Nummer geht verloren. Du bekommst einen Alarm, und die Bestellung steht mit dem fehlenden Feld auf der Rechnungsseite.
- Storno-Rechnungen haben dasselbe Format wie die ursprüngliche Rechnung.
- Bleiben nach einem Absturz des Servers Dateien ohne Rechnung liegen, zeigt die Rechnungsseite sie an. Gelöscht wird nur, was du auswählst und bestätigst.

## Geändert

- Die Texte zur Aufbewahrung von Rechnungen nennen acht statt zehn Jahre. Das CMS löscht weiterhin keine Rechnung.
- Die Rechnungsseite nennt die Fristen zur E-Rechnung. Den Hinweis kannst du ausblenden.
- Fehlt bei Reverse Charge deine eigene USt-IdNr., weist die Rechnungsseite darauf hin.
- Gilt für deine Leistungen ein Hinweis zur Steuerbefreiung, bleibt er auch dann auf der Rechnung, wenn der Kunde in der Kasse eine USt-IdNr. angibt.
- Die Mail zu einer E-Rechnung nennt das Format.
- Für Entwickler: `InvoiceService::createForOrder()` liefert in einer eigenen, schon länger offenen Transaktion die vorhandene Rechnung statt einer zweiten.

## Behoben

- Das Formular der Kasse war neben der Bestellübersicht sehr schmal, vor allem im Standard-Theme und auf dem Handy. Reicht der Platz nicht, steht die Übersicht jetzt unter dem Formular.
- Wurde eine Zahlung beim Verbuchen zurückgenommen oder brach das Erstellen ab, konnte eine Rechnungsdatei ohne Rechnung zurückbleiben. Das CMS räumt sie jetzt weg.
- Rechnungen für Verlängerungen nannten im Leistungszeitraum einen Tag zu viel, er überschnitt sich mit der nächsten Rechnung. Die Zeiträume schließen jetzt aneinander an.
- Entstand nach einer Erstattung keine Storno-Rechnung, fiel das nicht auf. Jetzt bekommst du einen Alarm.

## Sicherheit

- Für das XML gelten dieselben Regeln wie für das PDF: Mitglieder laden nur ihre eigenen Rechnungen, und in der fremden Ansicht ist der Abruf gesperrt.
- Wurde eine Rechnungsdatei nachträglich verändert, verschickt das CMS sie nicht mehr per Mail. Bisher sperrte es nur das Herunterladen.
- Eine USt-IdNr. prüft das CMS nur auf die richtige Schreibweise. Kundendaten gehen dafür an keinen fremden Dienst.

Alle Änderungen aus 4.5.x und 4.4.x stehen im Changelog.
