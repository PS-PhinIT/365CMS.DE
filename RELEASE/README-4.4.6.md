# 365CMS – Release-Pakete 4.4.6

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

## Hinweise zu 4.4.6

- Keine Schemaänderung (v30). Beim Update von 4.3.x gelten die Hinweise zu 4.4.0.
- Nach dem Update eine neue Vollsicherung anlegen: Ältere enthalten die privaten Dateien nicht. Die Sicherungen werden größer; ohne Verschlüsselung liegen personenbezogene Dateien lesbar im Backup-Verzeichnis. Eigene Ordner von Plugins im privaten Speicher gehören nicht dazu.
- Mollie und Stripe: prüfen, ob nach früheren Paketwechseln oder gelöschten Konten noch Abos laufen. Eingeschränkte Stripe-Schlüssel brauchen zusätzlich Leserechte für PaymentIntents und Invoices.
- Ohne kostenloses Paket verlieren Konten ohne Abo den Zugriff auf Paketleistungen. Bei Bedarf ein Paket zum Preis 0 anlegen.
- Erstellte Rechnungen bleiben unverändert. Bei kleinen Beträgen prüfen, ob ein falscher Steuersatz eine Stornorechnung nötig macht.
- Früher umbenannte Rollen: Pflicht zum zweiten Faktor, SSO-Zuordnung und Downloads prüfen.
- Ablaufdaten prüfen: Beim ersten Cron-Lauf gehen veröffentlichte Inhalte mit erreichtem Ablaufdatum auf Entwurf.
- LDAP: Früher gesetzte lokale Passwörter gelten weiter. Wer im Verzeichnis gesperrt wird, muss auch im CMS deaktiviert werden.
- Zusammengelegte Schlagwörter trennt das Update nicht, sie müssen in den Beiträgen neu eingetragen werden.
- Tabellen mit Zellen über 5.000 Zeichen lassen sich erst nach dem Kürzen wieder speichern.
- Weiterleitungen, die in unterschiedlicher Schreibweise aufeinander zeigen, bleiben eine Schleife. Eine der beiden Regeln löschen.
- Eigene Themes mit angepasster `blog-single.php`: das versteckte Feld `lang` aus dem Standard-Theme übernehmen.
- Plugins mit Shellaufrufen in Backticks lassen sich nicht mehr aktivieren; aktive laufen weiter.
- Früher aus WordPress importiert: prüfen, ob passwortgeschützte Beiträge, private englische Fassungen oder Formulareingänge öffentlich sind. Das Update ändert ihren Status nicht. Canonicals, die genau der alten Adresse entsprechen, leert es einmalig.
- Einen laufenden WordPress-Import vor dem Update abschließen. Offene Editoren speichern und nach dem Update neu laden.
- Audit-Protokoll: Der Schlüssel eines Alarms steht im Feld `alert` statt maskiert in `alert_key`.

## Hinzugefügt
- Vollsicherungen enthalten auch die privaten Dateien: geschützte Downloads, Rechnungen, Anhänge aus Formularen und Forum, Medien-Papierkorb. Sie liegen in einem eigenen Archiv.
- Warnung vor überschriebenen Änderungen jetzt auch bei Tabellen, Hub-Sites und Templates, Menüs, Wissensdatenbank, Block-Vorlagen, Übersetzungen, Fachglossar und eigenen Inhaltstypen. Die Eingaben bleiben stehen, „Trotzdem speichern“ überschreibt erst nach Rückfrage.
- Import/Export überträgt SEO-Angaben (noindex, Canonical, Social-Angaben, Fokuswort) sowie Ablauf- und Wiedervorlagedatum.
- *Pakete → Einstellungen*: nie bezahlte Bestellungen nach einer Frist löschen. Ab Werk aus.
- *Bestellungen → Paket zuweisen*: Kontensuche bei mehr als 500 Konten.
- Cookie-Manager: eigene Felder für englische Texte.
- Sitemap: öffentliche Downloads und ihre Übersicht.
- Zwei Alarme: ein Abo ließ sich beim Zahlungsanbieter nicht beenden, und eine Erstattung passt zu keiner Bestellung.
- Hook `cms_modules_updated` nach dem Speichern der Modulschalter.

## Geändert
- Adminbereich mit etwas mehr Farbe: Jeder Bereich hat einen eigenen Ton am Symbol in der Seitenleiste, über dem Seitentitel, auf Kacheln und Kennzahlen.
- Mediathek, Rechnungen und Paketzuweisungen sind in Seiten aufgeteilt.
- Import: Tabellen und Hub-Sites kommen vor Seiten und Beiträgen an die Reihe. Vor dem Überschreiben entsteht eine Revision, und Seiten mit einem Datum in der Zukunft werden als Entwurf angelegt.
- Medienexport ohne Obergrenze. Ist das Archiv zu groß für den Import, steht das im Ergebnis.
- Verwendungsnachweis der Medien kennt auch Social-Bilder, Startseite, Logos und Favicon. Solche Bilder lassen sich nicht mehr versehentlich umbenennen.
- Bestellungen mit offener Online-Zahlung lassen sich nur stornieren, nicht löschen. Beim Wechsel auf erstattet oder storniert nennt die Meldung die offenen Schritte.
- Pakete lassen sich nicht löschen, solange Gruppen, Probeabos oder pausierte Abos sie nutzen oder sie das Standardpaket sind.
- Pflichtfelder gelten auch beim Einreichen und Freigeben. Sammelaktionen nennen übergangene Inhalte.
- Tabellenzellen über 5.000 Zeichen werden mit Zeile und Spalte abgelehnt statt still gekürzt.
- Veröffentlichen lehnt ein Ablaufdatum ab, das vorbei ist oder vor dem Veröffentlichungstermin liegt. Ausnahme: Einstellung „Sichtbar lassen, nur Hinweis“.
- Adressen, die ein Inhalt im Papierkorb belegt, nennt die Meldung. Vor dem Wiederherstellen einer Version steht dort, was unverändert bleibt.
- Plugins und Themes stehen wie 365CMS unter AGPL-3.0-or-later. Der Lizenztext liegt jedem Paket bei.
- Plugins, die ein anderes aktives Plugin braucht, lassen sich nicht deaktivieren. Themes, die eine neuere Version verlangen, lassen sich nicht aktivieren.
- Installer: prüft die Datenbankrechte vorab und lehnt Installationen in einem Unterordner ab.
- Newsletter-Import, API-Medienliste, Linkprüfung, Import-Vorschau, Sitemap und das Leeren des Papierkorbs sind bei großen Mengen deutlich schneller.
- Selbstauskunft enthält die Protokolleinträge zum eigenen Konto und alle Rechnungen.
- Feeds von Kategorien und Schlagwörtern ohne öffentlichen Beitrag antworten mit 404.
- `retention:run` gibt die Zahl je Löschregel zusätzlich als Liste aus.
- Standardfarben von Cookie-Banner und neuen Hub-Sites haben mehr Kontrast.
- WordPress-Import (`cms-importer` 3.2.4): Eigene Inhaltstypen kommen nur noch als Entwurf herein. „Nur SEO bereinigen“ setzt nur importierte und seitdem unveränderte Werte zurück. `cms_importer_content_reset` nennt den Umfang (`content`, `posts`, `pages`).
- Feed-Artikel: Die Aufbewahrung zählt ab dem späteren von Erscheinen und Abruf, bei wöchentlichen Digests mindestens acht Tage.

## Entfernt
- *Pakete → Einstellungen*: Testphase, Kündigungsfrist, Rechnungspräfix und nächste Rechnungsnummer. Die Felder hatten nie eine Wirkung, der Nummernkreis steht unter *Rechnungen*.

## Behoben
- Verwaltung: Wer länger als eine Stunde an einem Formular schrieb, verlor beim Speichern alle Eingaben. Offene Seiten verlängern ihr Token jetzt selbst, sonst lassen sich die Eingaben erneut absenden. Das gilt auch für zu große Formulare, Profil und private Nachrichten.
- Hub-Sites ließen sich über die Schaltfläche nicht speichern.
- Seiteneditor lud mit einer eingeschalteten Zusatzsprache nur zur Hälfte, und Speichern löschte SEO-Angaben.
- Mollie: Beim Paketwechsel lief das alte Abo weiter und wurde neben dem neuen abgebucht.
- Stripe: Erstattungen und Rückbuchungen von Abo-Zahlungen wurden keiner Bestellung zugeordnet.
- Zahlungsmeldungen gingen verloren, wenn das Speichern scheiterte. Jetzt wird jede genau einmal verbucht.
- Konto löschen beendet zuerst laufende Abos beim Zahlungsanbieter. Gelingt das nicht, nennt die Meldung das Abo.
- Rechnungen zeigten bei kleinen Beträgen einen falschen Steuersatz, etwa 19,07 %.
- Kleinunternehmer: Die Kasse berechnete Mehrwertsteuer.
- Kasse: Postleitzahl und Ort wurden nur im Browser verlangt.
- Konten ohne Abo erhielten das günstigste kostenpflichtige Paket, wenn es kein kostenloses gab.
- Geleerte oder ungültige Zahlen, Farben und Adressen in Einstellungen überschrieben den gespeicherten Wert, meist mit der kleinsten erlaubten Zahl.
- Mail-Warteschlange: Lehnte der Server die Absenderadresse ab, galten alle wartenden Mails als fehlgeschlagen. Jetzt bleiben sie drei Tage lang offen.
- Newsletter: Abmelden, Löschen und Stoppen wirkten nicht auf Mails, die schon in der Warteschlange standen. „Im Browser ansehen“ führte während des Versands auf eine Fehlerseite.
- Rollen- und Forenrechte: Beim Speichern gingen Rechte verloren, wenn die Seite lange offen war oder das Formular zu viele Felder hatte.
- Anmeldung: Passwörter mit Leerzeichen am Rand sperrten das Konto aus. Backup-Codes ließen sich neben einer Authenticator-App nicht eingeben. Konten mit LDAP bestanden keine Passwortabfrage. „Angemeldet bleiben“ ging nach einer Passwortänderung verloren.
- Zwei-Faktor-Einrichtung: Ein vertipptes Passwort machte den gescannten QR-Code ungültig.
- Schlagwörter wie „C“, „C#“ und „C++“ wurden zu einem zusammengelegt.
- Freigeben veröffentlichte auch Änderungen, die nach dem Öffnen des Editors dazukamen. Jetzt zeigt der Editor zuerst den aktuellen Stand.
- Beiträge und Seiten werden ganz oder gar nicht gespeichert. Nach einem Datenbankfehler blieb sonst halb gespeicherter Text öffentlich. Zu lange Adressen in SEO-Angaben werden gemeldet statt still verworfen.
- Wieder veröffentlichte Inhalte mit altem Ablaufdatum blieben dauerhaft online.
- Englische SEO-Angaben gingen verloren, wenn die Fassung geleert und wieder gefüllt wurde. Eine alte Übersetzungsversion galt nach dem Wiederherstellen als aktuell.
- Geänderte Adressen von Entwürfen legten öffentliche Weiterleitungen an.
- Import mit Überschreiben löschte Kategorien und Schlagwörter vorhandener Beiträge. Importierte Beiträge zeigten teils fremde Tabellen.
- Medien: Ordner mit Umlauten ließen sich nicht öffnen, „Bild per URL“ schlug fehl, RAR und AAC wurden abgelehnt, und eigene Bilder mit Namen wie `sommer-banner.jpg` fehlten im Export.
- Tabellen-Export als CSV und JSON antwortete mit 404, wenn die Tabelle nur in eigenen Inhaltstypen oder weiteren Sprachen stand.
- Übersetzungsübersicht berücksichtigte nur die 2.000 neuesten Inhalte je Art.
- Bestellungen ließen sich ab 5.001 Zeilen nicht mehr exportieren.
- Englisch: Unterseiten des Forums waren nicht erreichbar, der Cookie-Banner war deutsch, die Suche listete Inhalte ohne englische Fassung, und nach der Anmeldung wechselte die Sprache.
- Weiterleitungen, deren Quelle sich vom Ziel nur in Schreibweise oder Akzenten unterscheidet, sperrten die Zielseite.
- Forum: Jede Ablehnung meldete eine abgelaufene Sitzung.
- Wiederherstellung: Nach einem Abbruch ging die Website mit unvollständigen Daten online. Jetzt bleibt sie gesperrt, `status` nennt den Snapshot vom Stand davor.
- Sicherungen mit Dateinamen, die sich nur in Groß- und Kleinschreibung unterscheiden, ließen sich nicht einspielen. Symbolische Links in gesicherten Ordnern werden gemeldet.
- Installer: Ein Fehler im letzten Schritt sperrte aus und hinterließ einen Standard-Admin.
- Datenbankausfall: Website, API und Cron antworten mit 503 statt 500, `update.php` nennt den Grund.
- Sicherheitsscan für Plugins: Fehlalarme bei Kommentaren, JavaScript und eigenen Methoden.
- Umbenannte Menüs sprangen auf den alten Namen zurück. Das Dashboard begrüßt mit dem Namen. Autorenkürzel in der Beitragsliste waren abgeschnitten.
- WordPress-Import: Text neben Bildern und Dateilinks ging verloren, Absätze zerfielen an fetten Wörtern und Links. Ein zweiter Lauf überschrieb nachbearbeitete englische Fassungen. Unterseiten mit gleichem Slug fehlten, Inhalte mehrerer Websites wurden vermischt, und die alte Adresse als Canonical hielt Beiträge aus der Sitemap.
- Feeds: Der tägliche Digest wanderte nach hinten und verschwieg gekürzte Artikel. Artikel ohne Datum erschienen wiederholt als neu, solche mit langen Kennungen fehlten.
- Webhooks: Ein kurzer Ausfall des Empfängers verwarf offene Zustellungen. Abgeschaltet wird erst nach 20 Fehlschlägen über mindestens 24 Stunden.
- Offsite-Sicherungen: Unvollständige Uploads zählten bei der Aufbewahrung mit und verdrängten gute Kopien. Dateigrößen werden nach dem Upload verglichen.
- Übersetzung: Lange Texte brachen ab und verbrauchten das Limit. Ein neuer Versuch setzt jetzt fort. Fachbegriffe in Adressen und Shortcodes bleiben unverändert.
- Alarme: Eine gescheiterte Alarm-Mail wird einmal nachgeholt.
- Barrierefreiheit: Bilddialog per Tastatur, Beschriftungen in Hub-Editoren und bei Datensicherungen.

## Sicherheit
- Eingaben in öffentlichen Formularen konnten Tabellen und Hub-Sites einblenden, auch nicht veröffentlichte.
- Kommentar-Umleitung, Suche, Feeds und Wissensdatenbank verrieten Adressen und Kategorien nicht öffentlicher Inhalte.
- Firewall: Eine Regel in der Simulation hob scharfe Sperren auf, und ab 501 Regeln wirkten neue nicht mehr. IPv6-Adressen greifen in jeder Schreibweise. Änderungen, mit denen Du Dich selbst aussperrst, werden abgelehnt.
- Rolle umbenennen hob die Pflicht zum zweiten Faktor auf.
- „Passwort vergessen“ gab LDAP-Konten ein lokales Passwort, das nach der Sperre im Verzeichnis weiter galt.
- Offene Links zum Zurücksetzen verfallen bei jeder Passwortänderung und bei „Überall abmelden“.
- Downloads für ein bestimmtes Paket wurden für alle Mitglieder sichtbar, wenn das Paket deaktiviert war.
- Löschanträge sperren auch Rechnungen aus Käufen ohne Konto.
- Neuinstallation löschte vorhandene Tabellen mit demselben Präfix ohne Rückfrage.
- Redaktionskonten konnten über eigene Inhaltstypen Bilder anderer Personen verschieben.
- Englische SEO-Angaben veröffentlichter Inhalte ließen sich ohne Freigaberecht ändern.
- WordPress-Import veröffentlichte passwortgeschützte Inhalte, private englische Fassungen und interne Daten wie Formulareingänge.
- Mitglieder-Abos enthielten Artikel aus Feed-Bereichen, die nicht mehr öffentlich sind.

Alle Änderungen aus 4.4.0 bis 4.4.5 stehen im Changelog.
