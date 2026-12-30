# 365CMS – Release-Pakete 4.4.4

Stand 30.12.2026, Datenbankschema `v30`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.1. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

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
- *Recht → Auskunft & Löschen → Anfrage erfassen*: DSGVO-Anfragen eintragen, die per E-Mail, Post oder Telefon kamen. Die Frist zählt ab dem Eingang.
- *Bestellungen → Aktive Zuweisungen → Abo beenden*: beendet ein Abo sofort, eine wiederkehrende Zahlung beim Anbieter ebenfalls. Action `cms_subscription_ended`.
- *E-Mail → Warteschlange*: endgültig fehlgeschlagene Mails einzeln oder alle erneut senden oder löschen.
- *Startseite → Inhalte*: vorhandene Kacheln bearbeiten statt nur löschen und neu anlegen.
- Mitgliederbereich unter `/en/member/…`, bisher eine Fehlerseite. Links und Formulare behalten die Sprache.

## Geändert
- Mailversand: Lehnt der Server die Zugangsdaten ab, stoppt der Lauf und alle Mails bleiben ohne gezählten Versuch in der Warteschlange. Vorübergehende Ablehnungen (Greylisting) werden später erneut versucht.
- KI-Einstellungen: Fehlermeldungen nennen die Ursache, etwa einen falschen Schlüssel oder ein erreichtes Limit. Die *Aufbewahrung* gilt jetzt täglich über den Cron, mindestens 31 Tage.
- `update:check` endet mit Exit 1 und `update_source_unreachable`, wenn keine Update-Quelle antwortet. Bisher meldete der Befehl „aktuell“.
- Ausgeführte Löschanträge bleiben als Nachweis ohne Angaben zur Person stehen. Alle erledigten DSGVO-Anträge verlieren diese Angaben nach drei Jahren.
- Selbstauskunft: zusätzlich Anzeigename und letzte Anmeldung.
- Pakete mit Bestellungen und Bestellungen mit gültiger Rechnung lassen sich nicht mehr löschen.
- Kommentare: Sammelaktionen bis 200 Einträge. Darüber lehnt das CMS ab, statt still zu kürzen.

## Entfernt
- Schalter ohne Wirkung: *Logging-Modus* und *Fehlerkontext speichern* (KI), *Interne Willkommensnachricht* (Mitglieder-Dashboard) und der abgeschaltete Sitemap-Ping an Google und Bing.

## Behoben
- Ungültige Eingaben in Einstellungen löschten den bisherigen gültigen Wert, und die Seite meldete „gespeichert“. Jetzt bleibt der alte Wert, und die Meldung nennt das Feld. Betroffen waren Einstellungen, E-Mail, SSO, Downloads, Cookies, Formulare, Startseite und Mitglieder-Dashboard.
- Anmeldung, Zwei-Faktor-Seiten, Downloads und Kommentarmeldungen zeigten unter `/en` deutsche Texte.
- Anmeldeseite: Der Hinweis zu Passwörtern nennt die eingestellte Richtlinie statt eines festen Texts.
- Mediathek: Verschieben überschrieb eine gleichnamige Datei im Ziel und verlor Alternativtexte. Große Auswahlen verarbeitet die Sammelaktion jetzt vollständig.
- Beiträge und Seiten: Die Sammelaktion *Veröffentlichen* überging Pflichtfelder. Suche und Seitenzahl bleiben nach Sammelaktionen erhalten.
- Unbekannte Platzhalter in der Beitrags-URL-Struktur wurden still zu festem Text. Jetzt meldet das CMS sie.
- *Mitglieder-Dashboard → Plugin-Widgets*: „Im Frontend anzeigen“ war nach jedem Laden wieder eingeschaltet.
- Neue Webhook-Empfänger mit ungültiger Adresse: Die Eingaben bleiben im Formular.
- Der Hinweis bei abgeschalteter Aboverwaltung wurde gespeichert, aber nie angezeigt.
- Marketplace-Adressen ließen sich nicht auf den Standard zurücksetzen.
- Forum: Der Name gesperrter Konten führte auf eine Fehlerseite.

## Sicherheit
- Ein Tippfehler in *Erlaubte externe Domains* (Downloads) oder *Erlaubte Domains* (SSO) leerte die Liste und hob damit die Beschränkung auf. Die bisherige Liste bleibt jetzt bestehen.

Alle Änderungen aus 4.4.0 bis 4.4.3 stehen im Changelog.
