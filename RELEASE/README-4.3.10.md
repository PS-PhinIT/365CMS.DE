# 365CMS – Release-Pakete 4.3.10

Stand 29.12.2026, Datenbankschema `v29`, PHP ab 8.4.1, Theme `cms-default` 1.2.0. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update von 4.3.9

1. `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. Datenbank-Update ausführen: `php cli.php schema:update --backup` oder *System → Updates → Datenbankschema*. Das Schema bleibt `v29`.
4. Eigene Links auf `/author/<name>` auf `/author/user-<id>` ändern; Autorenseiten unter dem Anmeldenamen sehen nur noch Angemeldete.
5. *Cookie-Manager* prüfen: Der Banner fragte bisher immer nach 182 Tagen erneut. Jetzt gilt die gespeicherte Laufzeit, in vielen Installationen 30 Tage.

Beim Update von 4.3.5 oder älter gelten zusätzlich die Upgrade-Hinweise zu 4.3.6 im Changelog (eigene Dateien im CMS-Verzeichnis vorher sichern, Schema `v29`, Suchindex neu aufbauen).

## Geändert
- `README.md` und `DOC/README.md` nennen keine Versionen und Neuerungen mehr; beides steht nur noch im Changelog.

## Behoben
- **Tabellen verloren Zellen:** Änderte der Server beim Speichern einen Spaltennamen (über 80 Zeichen, HTML, leer oder doppelt), wurde die Spalte leer gespeichert. Im Editor überschrieb eine Spalte die andere, wenn beide denselben Namen bekamen; jetzt hängt er eine Nummer an.
- *Performance*: Minimiertes CSS zerstörte Ausdrücke wie `calc(100% + 4px)`, Selektoren mit Leerzeichen vor `:` und relative Verweise auf Bilder und Schriften; minimiertes JavaScript konnte bei Kommentaren, regulären Ausdrücken und Anweisungen ohne Semikolon brechen. Beide nutzen jetzt das geprüfte Verfahren des Adminbereichs.
- *Performance → Lazy Loading* wirkt auch auf Bilder des Standard-Themes. In Übersichten lädt das erste Bild sofort.
- *Formulare*: Eine Absendung über der PHP-Grenze `post_max_size` zeigt eine Meldung mit der Grenze statt eines leeren Formulars; die Schnittstelle antwortet mit 413. Hinweis und Meldung am Dateifeld nennen die tatsächlich wirksame Grenze.
- *Formulare*: Unbekannte Platzhalter in Mailvorlagen bleiben leer, statt wörtlich in der Mail zu stehen. Text in geschweiften Klammern aus der Nachricht bleibt erhalten.
- Eine neue Seite oder ein neuer Beitrag unter einer früher umbenannten Adresse ist erreichbar. Bisher leitete die alte automatische Weiterleitung weiter; von Hand angelegte Regeln bleiben unberührt.
- *Mitgliederprofil*: Scheitert das Speichern, bleiben auch Ort, Social-Link, Bild und eigene Felder unverändert.
- *Einstellungen → Allgemein*: Der Hinweis zum Standard-Editor nennt jetzt, wofür die Auswahl gilt; Seiten und Beiträge verwenden immer Editor.js.
- Kategorien mit vielen Beiträgen laden schneller (20.000 Beiträge: etwa 40 ms statt 2,5 s), ebenso die hinteren Seiten großer Schlagwörter.
- **SEO-Weiterleitungen** auf fremde Adressen, auf die eigene volle Adresse und auf Pfade mit Umlauten führten auf die Startseite. Sie führen jetzt auf ihr Ziel. Ziele mit anderen Schemas als `http` und `https` weist das Formular ab.
- **Abgeschnittene Texte:** In Titeln, Auszügen, SEO-Feldern, Namen, Beschreibungen, Nachrichten und Kommentaren fehlte alles ab einem „<“ („TLS <1.2 deaktivieren“ wurde „TLS“). Bereits gekürzte Texte bitte neu eingeben.
- Entwürfe bekamen beim Anlegen ein Veröffentlichungsdatum und behielten es, wenn sie später erschienen. Das Datum bleibt jetzt leer und wird beim Veröffentlichen gesetzt.
- Kommentare zeigten `&amp;` statt „&“.
- *Landing Page*: Gelöschte Standard-Kacheln kamen zurück. Text und Adresse des CTA-Buttons wurden nicht gespeichert.
- *Mitgliederbereich → Plugin-Widgets*: Ausgeblendete Widgets verschwanden aus der Liste und ließen sich nicht wieder einblenden.
- Umlaute in Adressen wurden an vielen Stellen gelöscht statt kodiert; aus `bücher.example` wurde eine andere Domain. Betroffen waren unter anderem Menüs, Hub-Sites, Cookie-Manager, SEO und Einstellungen.
- *Cookie-Manager*: „Laufzeit“ und „Stil“ wirken jetzt im Banner. Platzhalter wie `_pk_*` bleiben in Cookie-Namen erhalten.
- *Editor*: Die Vorschau zeigt Überschriften wieder in der Größe, die sie im Beitrag haben.
- *Admin*: Warnmarken, etwa „302“ bei Weiterleitungen, sind wieder lesbar.
- Wird ein Formular der Verwaltung abgewiesen, bleiben die Eingaben stehen, zum Beispiel eine Newsletter-Kampagne ohne Betreff. Passwörter und Schlüssel sind neu einzugeben.
- Slugs von Hub-Sites, Tabellen, Gruppen, Paketen, Cookie-Kategorien und Newsletter-Segmenten schreiben Umlaute um („Grüße“ wird `gruesse`). Überlange Slugs von Seiten und Beiträgen werden gekürzt, statt mit „Bitte Logs prüfen“ zu scheitern.
- *Medien → Einstellungen* nennt für kleine und mittlere Vorschaubilder die tatsächliche Grenze von 4000 px. Tabellenbeschreibungen verlieren bei Umbrüchen keinen Abstand mehr. *Pakete* weist darauf hin, dass Testphase und Kündigungsfrist noch nicht ausgewertet werden.
- Neue Testsuiten `frontend-assets`, `forms`, `content-publishing` und `public-abuse`.

## Sicherheit
- Mitglieder konnten über ihren Profiltext interne Block-Vorlagen nach Nummer auslesen. Vorlagen, Formulare und Downloads wirken in Profiltexten nicht mehr, auch nicht in früher gespeicherten.
- Wer einen Formulareingang endgültig löscht (von Hand, per Löschfrist oder Datenschutzanfrage), entfernt damit auch die zugehörigen Mails aus der Warteschlange. Mails von vor dem Update tragen keine Zuordnung; sie verschwinden mit der Aufbewahrungsfrist der Warteschlange.
- Hinter einem CDN ließ sich mit dem Header `X-Forwarded-Host` eine Seite zwischenspeichern, deren Stile und Skripte auf die `www`-Variante der Adresse zeigten; andere Besucher sahen sie ohne Gestaltung. Es gilt jetzt der `Host`-Header.
- Die Suchfelder in Kategorien, Schlagwörtern, Wissensdatenbank, Glossar, Downloads und Feeds zählen zum Kontingent der Seitensuche (30 je Minute und IP). In Kategorien und Schlagwörtern bricht eine zu lange Suche ab, statt die Datenbank zu blockieren.
- Eingangsbestätigungen der Formulare und Bestätigungsmails des Newsletters sind je Postfach begrenzt. Bisher zählte jede Unteradresse (`name+1@…`) einzeln.
- Die Admin-Adresse steht nicht mehr in den strukturierten Daten der Seiten, dort erscheint nur noch die Kontaktadresse aus den Einstellungen. `security.txt` nennt sie ebenfalls zuerst.
- Autorenseiten unter dem Anmeldenamen (`/author/<name>`) gibt es nur noch für Angemeldete, weil sich Anmeldenamen sonst durchprobieren ließen. Das CMS selbst verlinkt `/author/user-<id>`; eigene Links auf den Namen bitte anpassen.
- *WordPress-Import* (cms-importer 3.2.3): Kommentare werden nur noch Konten mit derselben bestätigten E-Mail-Adresse zugeordnet. Bisher genügte ein gleicher Anzeigename, und die Datenauskunft dieses Kontos enthielt dann fremde Angaben. Als Autor kommen automatisch nur Konten der Redaktion in Frage.
- *Newsletter*: Die Bestätigungsmail geht erst nach der Antwort hinaus (PHP-FPM, LiteSpeed). Vorher verriet die Wartezeit, ob eine Adresse schon angemeldet ist.
- Bibliotheken: `egulias/email-validator` 4.0.7 und `masterminds/html5` 2.15.1 schließen gemeldete Lücken (Zeilenumbrüche in Adressen, hohe Rechenzeit bei tief verschachteltem HTML und langen Domains). `league/commonmark` bleibt auf 2.11.5: Die gemeldete Erweiterung ist nicht enthalten.
