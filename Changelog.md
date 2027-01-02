# Changelog

Alle nennenswerten Änderungen an 365CMS stehen in dieser Datei, die neueste Version zuerst.

Der Aufbau folgt „Keep a Changelog“: Je Version gibt es die Abschnitte Hinzugefügt, Geändert, Veraltet, Entfernt, Behoben und Sicherheit, soweit es dort etwas zu melden gibt. Die Versionsnummern orientieren sich an Semantic Versioning (Major.Minor.Patch), das Datum steht im Format JJJJ-MM-TT. Die Vorversionen 0.5 bis 0.9 stehen in einem gemeinsamen Abschnitt. Die Reihen 1.0 bis 3.5 sind je Minor-Version zusammengefasst, weil dort oft Dutzende bis mehrere hundert Patch-Versionen in kurzer Zeit erschienen. Ab 4.0 steht jede Version einzeln.

## [4.6.1] - 2027-01-02

### Hinzugefügt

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

### Geändert

- Seiten mit einem Termin in der Zukunft erscheinen erst dann, auch in Suche, Sitemap, Tabellen und als zugeordnete Rechtstexte. Seitenliste und Redaktionskalender zeigen sie als geplant.
- Veröffentlichst du einen Seitenentwurf, erscheint die Seite sofort, auch wenn noch ein künftiger Termin eingetragen war.
- Geplante Inhalte erscheinen zum Termin sofort in Übersichten und Sitemap, ohne auf den Cron zu warten.
- Beiträge im Papierkorb öffnen sich auf der Website auch für Administratoren nicht mehr, wie es bei Seiten schon war. In der Verwaltung bleiben sie erreichbar.
- Downloads für Mitglieder folgen jetzt derselben Karenz wie die Limits: Schlägt eine Abbuchung fehl, bleiben sie bis zum Ende der Karenz offen.
- Ein Paket lässt sich nicht löschen, solange ein Download oder eine Zugriffsregel es verlangt, eine Gruppe nicht, solange eine Regel sie nennt. Die Meldung nennt die Stellen.
- Beim Verschieben und Löschen einer Kategorie siehst du, welche Rollen und wie viele Inhalte das betrifft.
- Rückgängig im Block-Editor nimmt auch Änderungen an Zusatzangaben eines Blocks zurück.
- Das Theme „Meridian CMS Default“ hat Version 1.3.6.
- Für Entwickler: Öffentliche Lesemethoden des Kerns, zum Beispiel von `PageManager`, liefern gesperrte Inhalte ohne Text.

### Behoben

- Downloads für Mitglieder blieben nach dem Ende, der Erstattung oder der Pause eines Abos abrufbar.
- Beiträge mit künftigem Termin nahmen schon vorher Kommentare an.
- Auf MySQL 8 lud die Startseite bei sehr vielen Beiträgen langsam.
- Zwei gleichzeitige Prüfungen auf Updates schrieben einen Fehler ins Protokoll.

### Sicherheit

- Gesperrter Text steht weder im Quelltext noch in Suche, Feed, Sitemap, API, PDF, Tabellen oder Newsletter. Auch die Zahl der Treffer verrät ihn nicht.
- Im Zweifel bleibt ein Inhalt gesperrt, zum Beispiel wenn eine Regel fehlt oder sich nicht lesen lässt.
- Für mehr Personen öffnen darf einen Inhalt nur, wer ihn veröffentlichen darf, mit Freigabestufen nur, wer Zugriffsregeln verwaltet. Vorher zeigt die Regelseite, wie viele Inhalte das betrifft.
- Bereiche gelten auf allen Wegen: in Editoren, Listen, Sammelaktionen, Freigaben, Release-Paketen, Übersetzungen und Papierkorb. Inhalte außerhalb des Bereichs verhalten sich, als gäbe es sie nicht.
- Alte und englische Adressen verraten Gästen nicht mehr die neue Adresse privater, geplanter oder zurückgezogener Inhalte.
- Unter *Zugriffsregeln* steht, welche Themes und Plugins Inhalte an den Regeln vorbei lesen.

**Upgrade-Hinweise**
- Schema v37 mit vier neuen Tabellen und einer neuen Spalte bei Beiträgen, Seiten, eigenen Einträgen und Kategorien. Vorhandene Inhalte bleiben unverändert. Lege vorher ein Backup an und führe danach das Datenbank-Update aus.
- Ab Werk gibt es keine Zugriffsregel und keine Bereiche, und außer Administratoren öffnet keine Rolle Beiträge und Seiten in der Verwaltung. Ohne dein Zutun bleibt alles Veröffentlichte öffentlich.
- Seiten mit einem Termin in der Zukunft verschwinden nach dem Update bis zu diesem Termin von der Website. Der Updater nennt ihre Zahl, zugeordnete Seiten wie Impressum oder Kontakt einzeln. Soll eine Seite gleich sichtbar sein, setze sie auf Entwurf und veröffentliche sie neu.
- Mitglieder ohne laufendes Abo laden Downloads für Mitglieder nicht mehr herunter. In der Karenz nach einer fehlgeschlagenen Abbuchung bleibt der Zugang bestehen.
- Zugriffsregeln schützen den Text, nicht die Dateien: Bilder und Dokumente im Medienordner bleiben über ihre Adresse abrufbar. Vertrauliche Dateien gehören in einen Download mit Zugriffsstufe.
- Titel, Auszug und Bild eines gesperrten Inhalts bleiben öffentlich. Soll ihn niemand bemerken, setze zusätzlich den Status „Privat“.
- Eigene Themes und Plugins können Inhalte selbst aus der Datenbank lesen und gesperrten Text zeigen. Sieh dir nach der ersten Regel Startseite, Archive und Suche als Gast an und prüfe den Abschnitt „Erweiterungen mit eigenem Zugriff“ unter den Zugriffsregeln.
- Baue den Suchindex unter *Werkzeuge → Suchindex* neu auf, sobald du Zugriffsregeln benutzt. Die Seite zeigt dann „Neuaufbau nötig“; gesperrter Text bleibt auch bis dahin aus den Treffern heraus.

## [4.6.0] - 2027-01-02

### Hinzugefügt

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

### Geändert

- Die Texte zur Aufbewahrung von Rechnungen nennen acht statt zehn Jahre. Das CMS löscht weiterhin keine Rechnung.
- Die Rechnungsseite nennt die Fristen zur E-Rechnung. Den Hinweis kannst du ausblenden.
- Fehlt bei Reverse Charge deine eigene USt-IdNr., weist die Rechnungsseite darauf hin.
- Gilt für deine Leistungen ein Hinweis zur Steuerbefreiung, bleibt er auch dann auf der Rechnung, wenn der Kunde in der Kasse eine USt-IdNr. angibt.
- Die Mail zu einer E-Rechnung nennt das Format.
- Für Entwickler: `InvoiceService::createForOrder()` liefert in einer eigenen, schon länger offenen Transaktion die vorhandene Rechnung statt einer zweiten.

### Behoben

- Das Formular der Kasse war neben der Bestellübersicht sehr schmal, vor allem im Standard-Theme und auf dem Handy. Reicht der Platz nicht, steht die Übersicht jetzt unter dem Formular.
- Wurde eine Zahlung beim Verbuchen zurückgenommen oder brach das Erstellen ab, konnte eine Rechnungsdatei ohne Rechnung zurückbleiben. Das CMS räumt sie jetzt weg.
- Rechnungen für Verlängerungen nannten im Leistungszeitraum einen Tag zu viel, er überschnitt sich mit der nächsten Rechnung. Die Zeiträume schließen jetzt aneinander an.
- Entstand nach einer Erstattung keine Storno-Rechnung, fiel das nicht auf. Jetzt bekommst du einen Alarm.

### Sicherheit

- Für das XML gelten dieselben Regeln wie für das PDF: Mitglieder laden nur ihre eigenen Rechnungen, und in der fremden Ansicht ist der Abruf gesperrt.
- Wurde eine Rechnungsdatei nachträglich verändert, verschickt das CMS sie nicht mehr per Mail. Bisher sperrte es nur das Herunterladen.
- Eine USt-IdNr. prüft das CMS nur auf die richtige Schreibweise. Kundendaten gehen dafür an keinen fremden Dienst.

**Upgrade-Hinweise**
- Schema v36 mit vier neuen Spalten bei den Rechnungen, vorhandene Daten bleiben unverändert. Lege vorher ein Backup an und führe danach das Datenbank-Update aus; E-Rechnungen lassen sich erst danach einschalten.
- E-Rechnungen sind ab Werk aus. Ohne dein Zutun entstehen weiter einfache PDF-Rechnungen, und die Kasse fragt nichts Neues.
- Laut Fachbeiträgen gilt die Pflicht zur E-Rechnung an Geschäftskunden in Deutschland seit dem 01.01.2027 für Unternehmen mit mehr als 800.000 Euro Umsatz im Vorjahr und ab 2028 für fast alle. Für Leistungen aus 2025 und 2026 reicht demnach ein PDF, wenn es bis zum 30.06.2027 beim Kunden ist. Kläre mit deiner Steuerberatung, was für dich gilt.
- Vor dem Einschalten brauchst du einen vollständigen Absender mit Anschrift, Land und Steuernummer oder USt-IdNr. Für XRechnung kommen Ansprechpartner, Telefon und E-Mail dazu, für E-Rechnungen mit Reverse Charge deine USt-IdNr.
- Ergänze deine Datenschutzerklärung, wenn du E-Rechnungen einschaltest, denn die Kasse speichert dann weitere Angaben. Ab diesem Moment enthält die Vorlage unter *Rechtstexte* einen passenden Absatz, er ersetzt keine rechtliche Prüfung.
- Vorhandene Rechnungen bleiben, wie sie sind. Brauchst du eine davon als E-Rechnung, stornierst du sie und stellst sie neu aus.
- Die Aufbewahrungstexte nennen jetzt acht Jahre. Gespeicherte Rechtstexte ändern sich nicht von selbst; prüfe dort die Angabe „zehn Jahre“.
- Sorgst du mit eigenem CSS für die Spalten der Kasse, sieh dir die Seite nach dem Update einmal an.

## [4.5.4] - 2027-01-02

### Hinzugefügt

- Listenansichten: Beiträge, Seiten, eigene Einträge, Benutzer, Kommentare, Bestellungen und Rechnungen lassen sich über die ganze Liste sortieren, auch mit einem Klick auf den Tabellenkopf.
- Für jede dieser Listen wählst du Spalten und Seitengröße. Mit „Für mich merken“ gilt die Auswahl bei jedem Aufruf.
- Filter, Sortierung, Spalten und Seitengröße speicherst du als Ansicht mit eigenem Namen. Eine davon kann beim Öffnen der Liste zuerst erscheinen.
- Ansichten lassen sich mit allen teilen, die dieselbe Liste öffnen dürfen. Zusätzliche Rechte bekommt dadurch niemand.
- Benutzer und eigene Einträge haben jetzt eine wählbare Seitengröße.
- Neue Karte „Barrierefreiheit prüfen“ im Editor von Beiträgen, Seiten und eigenen Einträgen: Sie nennt zum Beispiel Bilder ohne Alternativtext, nichtssagende Links und übersprungene Überschriften, auch vor dem Speichern.
- Neuer Bericht *Barrierefreiheit prüfen* über alle veröffentlichten Inhalte, mit Filtern nach Art, Sprache, Regel und Gewicht. Funde blendest du mit einem Grund aus, sie bleiben weg, solange sich die Stelle nicht ändert.
- Geprüft wird nach dem Speichern und einmal am Tag. Beides lässt sich im Bericht ausschalten. Der Prüfer sperrt nichts und ist eine Hilfe, kein Nachweis, dass deine Website gesetzliche Vorgaben erfüllt.
- Bildblock und Bildkarussell haben ein eigenes Feld für den Alternativtext. Bleibt es beim Bild leer, gilt weiter die Bildunterschrift.
- „Als Benutzer ansehen“: Du siehst die Website 15 Minuten lang wie ein Mitglied, zum Beispiel um einer Fehlermeldung nachzugehen. Ändern kannst du dabei nichts, und ein Balken auf jeder Seite nennt Konto und Restzeit.
- Neue Seite *Protokoll „Als Benutzer ansehen“*: wer wann welches Konto mit welchem Grund angesehen hat und welche Seiten aufgerufen wurden. Einträge löscht das CMS nach 180 Tagen, die Frist ist einstellbar, mindestens 90 Tage.
- Die Auskunft nach DSGVO enthält eigene Listenansichten und jede Ansicht des eigenen Kontos mit Zeit und Grund.
- Zwei neue Rechte: `lists.share` und `users.view_as`. Nach dem Update hat sie nur die Rolle Administrator.
- Für Entwickler: Filter `cms_admin_list_columns` und `cms_view_as_safe_routes`, Hooks `cms_accessibility_checked`, `cms_view_as_started` und `cms_view_as_ended` sowie die Angabe `view_as_safe` für Kacheln im Mitgliederbereich.

### Geändert

- Die Sortierung von Beiträgen und Seiten gilt für die ganze Liste, bisher nur für die sichtbare Seite.
- Der Papierkorb eigener Einträge zeigt das zuletzt Gelöschte zuerst.
- Das *SEO-Audit* zählt Bilder ohne Alternativtext auch in Bild-, Galerie- und Karussellblöcken. Der SEO-Wert einzelner Inhalte kann dadurch sinken, obwohl du nichts geändert hast.

### Behoben

- Dateianhänge ohne Titel zeigen jetzt den Dateinamen oder „Download“. Bisher war der Link leer.
- Bilder innerhalb eines Absatzes erscheinen wieder, wenn ein Inhalt als reines HTML gespeichert ist, zum Beispiel nach einer Übernahme.
- Sehr lange Inhalte in reinem HTML bereitet das CMS deutlich schneller auf.
- Nach einem Update am Tag der Veröffentlichung konnte die Website stundenlang langsamer laufen, weil PHP die neuen Dateien nicht zwischenspeicherte. Künftige Updates setzen die Zeit der Dateien richtig.

### Sicherheit

- „Als Benutzer ansehen“ ist ab Werk aus. Der Start verlangt einen Grund und dein Passwort oder eine Microsoft-Anmeldung aus den letzten zehn Minuten.
- Ansehen lassen sich nur aktive Konten mit einfachen Mitgliedsrechten, keine Administratoren, Redakteure oder Moderatoren.
- Nachrichten, Profil, Sicherheit, Rechnungen und private Dateien des Mitglieds bleiben gesperrt, ebenso die Verwaltung, alle Formulare und `update.php`. Auch die Datenbank lehnt in der Ansicht jede Änderung ab.
- Jeder Aufruf steht im Protokoll, bevor die Seite erscheint. Lässt er sich nicht speichern, gibt es keine Ausgabe.
- Ansichten speichern Suchbegriffe bei Benutzern, Kommentaren, Bestellungen und Rechnungen nicht, weil sie Personendaten enthalten können.

**Upgrade-Hinweise**
- Schema v35 mit fünf neuen Tabellen, vorhandene Daten bleiben unverändert. Lege vorher ein Backup an und führe danach das Datenbank-Update aus; gespeicherte Ansichten, der Bericht und „Als Benutzer ansehen“ gehen erst danach.
- Ergänze deine Datenschutzerklärung, bevor du „Als Benutzer ansehen“ einschaltest. Ein Textvorschlag steht neben dem Schalter, er ersetzt keine rechtliche Prüfung.
- Sinkt nach dem Update ein SEO-Wert, fehlen dort meist Alternativtexte. Der Bericht *Barrierefreiheit prüfen* zeigt die Stellen.
- Die tägliche Prüfung braucht einen eingerichteten Cron. Ohne ihn startest du sie im Bericht mit „Jetzt prüfen“.
- Seiten und Kacheln von Plugins sind in der fremden Ansicht gesperrt, bis sich das Plugin als sicher meldet.

## [4.5.3] - 2027-01-01

### Hinzugefügt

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

### Geändert

- Das Bild eines Downloads steht im Editor jetzt im eigenen Abschnitt „Bilder“ und heißt „Download-Bild“ statt „Titelbild“.
- Geteilte Links auf Downloads zeigen immer das Download-Bild oder das Kategoriebild, auch ohne englische Fassung.
- Die Medienverwaltung nennt unter „Verwendet in“ auch Screenshots und Kategoriebilder.
- Nimmt GitHub keine Abfragen mehr an, warten die Downloads und das Laden der Dokumentation gemeinsam. Die Meldung nennt die Uhrzeit.

### Behoben

- Nach der Umstellung auf WebP fehlten Bilder unter „Verwendet in“.
- In der Großansicht von Galerien fehlte das Zeichen auf dem Knopf „Nächstes Bild“.
- Im Standard-Theme waren Listen und Angaben der Downloads eingerückt und hatten falsche Abstände.
- Eine zweite Installation mit anderem Präfix in derselben Datenbank legt jetzt alle Tabellen an. Bisher fehlten ihr einige, zum Beispiel für Downloads und Formulare.

### Sicherheit

- Private Repositorys und unveröffentlichte Releases übernimmt das CMS nie, auch nicht mit einem Zugangsschlüssel, der sie lesen darf. Wird ein Repository privat, hält die Verbindung beim nächsten Abgleich an.
- Der freiwillige Zugangsschlüssel wird verschlüsselt gespeichert, nur an GitHub gesendet und nie wieder angezeigt.
- Texte von GitHub kommen nur als reiner Text auf die Website. Übernommene Bilder prüft das CMS am Inhalt, SVG lehnt es ab.
- Seitenaufrufe fragen GitHub nie ab. Bei geschützten Downloads sehen nur Besucher mit Zugriff, aus welchem Repository sie stammen.

**Upgrade-Hinweise**
- Schema v34 mit fünf neuen Tabellen und drei Spalten. Lege vorher ein Backup an und führe danach das Datenbank-Update aus; bei mehr als 5.000 Downloads gibt es die neuen Bildfunktionen erst danach.
- Vorhandene Downloads behalten nach dem Update ihr Aussehen, bis auf die berichtigten Abstände. Alle Bilder kann jeder sehen, auch bei Downloads nur für Mitglieder.
- Hast du Bilder schon auf WebP umgestellt, starte in den Medienwerkzeugen einmal „Verwendungsindex neu aufbauen“.
- Eigene Vorlagen für Downloads laufen weiter. Die Galerie zeigen sie erst, wenn dein Theme sie einbaut.
- Für den Abgleich muss dein Server `api.github.com` und `raw.githubusercontent.com` erreichen. Hast du externe Zieldomains eingeschränkt, ergänze `github.com`. Der automatische Abgleich braucht einen eingerichteten Cron.
- Verbindest du Repositorys, nenne GitHub in deiner Datenschutzerklärung und prüfe die Lizenz. Bei Repositorys anderer ist „nur melden“ die sichere Wahl.

## [4.5.2] - 2027-01-01

### Hinzugefügt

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

### Geändert

- `/cookie-einstellungen` leitet auf `/cookies` um. Liegt dort schon eine eigene Seite oder Weiterleitung, bleibt sie, die Cookie-Seite behält ihre alte Adresse, und der Cookie-Manager sagt es dir.
- Der Seitenfuß des Standard-Themes verlinkt „Cookies und Dienste“ immer, auch ohne Cookie-Banner.
- „Einwilligung widerrufen“ und „Ablehnen“ löschen die eingetragenen Cookies der freiwilligen Dienste sofort, soweit der Browser das zulässt.
- Die Nummer der Matomo-Website und interne Kürzel stehen nicht mehr auf der öffentlichen Cookie-Seite.
- Der Broken Link Checker meldet Links auf eine ausgeschaltete Download-Seite und schlägt, wenn möglich, die Datei selbst vor.

### Behoben

- Die Cookie-Seite antwortete mit 404, wenn das Modul „Recht“ aus war.
- Ohne Cookie-Banner zeigten Themes mit eigener Vorlage Knöpfe, die nichts bewirkten, und blieben bei „wird geladen“ stehen.
- Suchmaschinen konnten für die Cookie-Seite CSS statt einer Beschreibung bekommen.
- Die englische Cookie-Seite zeigte den Text zu Matomo auf Deutsch, und `/en/cookie-settings` führte ins Leere.
- Die Rollenverwaltung nannte zwei Rechte auf Englisch. Sie heißen jetzt „Medien verwalten“ und „Downloads verwalten“.

### Sicherheit

- Eingesandte Dateien liegen im privaten Speicher und sind erst nach der Übernahme abrufbar. Aus übernommenen JPG-, PNG- und WebP-Bildern entfernt das CMS Standort und Kameradaten.
- Programme, Skripte, HTML, SVG, XML und Office-Dateien mit Makros nimmt die Upload-Seite nie an, auch nicht über eigene Endungen.
- Einen Virenscanner bringt das CMS nicht mit. Ein Plugin kann Dateien prüfen; ohne Plugin weist der Eingang darauf hin.

**Upgrade-Hinweise**
- Schema v33 mit drei neuen Tabellen. Lege vorher ein Backup an und führe danach das Datenbank-Update aus.
- Von 4.5.1 aus bleiben eigene Dateien und Ordner beim Update erhalten. Kommst du von einer älteren Version, sichere sie vorher, auch `DOC` im Hauptverzeichnis.
- Bindet dein Theme eine eigene Cookie-Vorlage ein, sieh dir die Seite nach dem Update einmal mit und ohne Banner an.
- Trage im Cookie-Manager die Dauer deiner Dienste ein und ergänze englische Texte, falls deine Website Englisch anbietet.
- Schaltest du die Download-Seite aus, prüfe feste Links auf `/downloads` in eigenen Themes. Das CMS entfernt sie nur aus Menüs und eigenen Ausgaben.
- „Nur Angemeldete“ gilt für die Seiten, nicht für die Dateien. Wer die Adresse einer Datei kennt, lädt sie weiter, solange der Zugriff des Downloads das erlaubt.

## [4.5.1] - 2027-01-01

### Hinzugefügt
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

### Geändert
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

### Behoben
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

### Sicherheit
- Nach dem Löschen eines Kontos blieben Anzeigename und Links aus dem Profil in den Tabellen der Link-Prüfung stehen. Sie verschwinden jetzt sofort.

**Upgrade-Hinweise**
- Schema v32: vorher ein Backup anlegen, danach das Datenbank-Update ausführen.
- Das Update ersetzt die `.htaccess`. Weicht deine ab, bleibt sie als `.htaccess.bak-<Version>` liegen. Eigene Regeln bitte in die neue Datei übernehmen, danach Server- und CDN-Cache leeren.

Dieses Update führt noch der Updater der installierten Version aus. Sichere vorher eigene `data/`, `vendor/`, `README.md`, `CHANGELOG.md`, `default.php`, `media-proxy.php` und `update.json` im CMS-Verzeichnis und eigene Dateien in Ordnern des CMS wie `assets/`. Von 4.3.11 oder älter aus sichere auch den Ordner `DOC`, bis 4.3.5 alles Eigene im CMS-Verzeichnis.

## [4.5.0] - 2026-12-31

### Hinzugefügt
- Befehlspalette in der Verwaltung: Strg+K (Mac: Befehl+K) oder „Suchen“ in der Kopfzeile öffnet Seiten, Aktionen und Inhalte mit wenigen Tasten, `#123` springt direkt zu einer Nummer. Sie zeigt nur, was das Konto öffnen darf; zuletzt genutzte Ziele stehen oben. Plugins ergänzen Einträge über den Filter `cms_admin_commands`.
- Versionen von Beiträgen, Seiten, Einträgen und Sprachfassungen nennen ihre Quelle, wenn sie nicht von einer Person stammt: Import, API, KI oder System.
- Diagnose: Liste der Plugins und Themes, die englische Texte noch direkt aus Spalten wie `title_en` lesen. Diese Spalten entfallen mit 5.0. `EnglishTextReader` und `EnglishTextWriter` ersetzen den direkten Zugriff.
- Kopfzeilen von Tabellen im Editor tragen `scope="col"`; Screenreader lesen zu jeder Zelle die passende Spalte vor.
- `EditorJsRenderer::isGeneratedFilenameCaption()` sagt Plugins und Themes, ob eine Bildunterschrift nur der Dateiname ist.
- Schema v31 als Grundlage für Arbeitsfassungen: Tabelle `content_drafts`, Spalte `source` an den Versionen, zwei Spalten an den Vorschau-Links. Selbstauskunft und Kontolöschung berücksichtigen die neue Tabelle.
- Arbeitsfassungen für Beiträge: Änderungen an veröffentlichten, geplanten und privaten Beiträgen lassen sich mit „Als Arbeitsfassung speichern“ sichern und später mit „Änderungen veröffentlichen“ freischalten. Besucher sehen sie vorher nicht. „Aktualisieren“ wirkt weiter sofort.
- Der Beitragseditor zeigt die Unterschiede zur veröffentlichten Fassung und kann die Arbeitsfassung nach Rückfrage verwerfen, auch ohne JavaScript. Frühere Versionen lassen sich „In die Arbeitsfassung laden“.
- Haben zwei Personen dieselbe Angabe geändert, fragt der Editor je Feld, welcher Text gilt; die Eingaben bleiben stehen. Änderungen, die dein Editor noch nicht gezeigt hat, gehen erst nach dem Ansehen online.
- Hat inzwischen jemand anders die Arbeitsfassung verworfen, veröffentlicht oder einen Wert zurückgenommen, fragt der Editor nach, statt still zu überschreiben. „Verwerfen“ löscht nur, was dein Editor gezeigt hat.
- Beitragsliste, Verlauf und Änderungsprotokoll nennen Arbeitsfassungen.
- Die Übersetzungsübersicht zeigt „In Arbeitsfassung“, wenn ein englischer Text schon begonnen, aber noch nicht veröffentlicht ist.
- „Bearbeitung übernehmen“ geht bei Beiträgen auch ohne JavaScript.
- Einstellungen → Inhalte: Voreinstellungen für den Block-Editor. Sie gelten für neue Links und neue Blöcke, zum Beispiel Überschriften, Listen, Bilder, Galerien, Tabellen und Buttons; vorhandene Inhalte bleiben unverändert.
- Zwei Domainlisten: Neue Links zu bezahlten oder Affiliate-Zielen beginnen mit „Bezahlt / Werbung“, Links zu nicht vertrauten Zielen mit „Nicht folgen“. Unterdomains zählen mit.
- Abstand zwischen Blöcken auf der Website wählbar: Vorgabe des Themes, eng, normal oder weit, auch in Vorlagen, Spalten und Akkordeons.
- Buttons und Link-Karten können externe Adressen im selben Tab öffnen. Vorhandene öffnen weiter in einem neuen Tab.
- `nofollow` in Forenbeiträgen und Signaturen lässt sich abschalten; `ugc` bleibt immer.
- Hooks für Plugins: `cms_register_draft_providers`, `cms_content_draft_saved`, `cms_content_draft_deleted` und `cms_content_draft_published`.
- Seiten: Änderungen an veröffentlichten, geplanten und privaten Seiten lassen sich als Arbeitsfassung speichern, vergleichen, verwerfen und veröffentlichen, samt Seitenvorlage, SEO-Angaben und eigenen Feldern. Ein geänderter Slug und seine Weiterleitung gelten erst nach dem Veröffentlichen.
- Seiten: Frühere Versionen lassen sich in die Arbeitsfassung laden; die Seitenliste kennzeichnet Seiten mit Arbeitsfassung.
- Eigene Inhaltstypen: Änderungen an veröffentlichten, geplanten und privaten Einträgen lassen sich als Arbeitsfassung speichern, vergleichen, verwerfen und veröffentlichen. Frühere Fassungen lassen sich in die Arbeitsfassung laden.
- Wissensdatenbank: Änderungen an aktiven Einträgen lassen sich als Arbeitsfassung speichern, vergleichen, verwerfen und veröffentlichen.
- Übersetzungen: Änderungen an veröffentlichten Sprachfassungen von Beiträgen, Seiten, eigenen Einträgen, Wissensdatenbank und Downloads lassen sich als Arbeitsfassung speichern, vergleichen, verwerfen und veröffentlichen. Frühere Versionen lassen sich in die Arbeitsfassung laden.
- Listen und Übersetzungsübersicht kennzeichnen Einträge und Sprachen mit Arbeitsfassung.
- Freigabe: Änderungen an veröffentlichten, geplanten und privaten Beiträgen, Seiten, eigenen Einträgen und ihren Sprachfassungen lassen sich als Arbeitsfassung einreichen, freigeben, mit Kommentar zurückgeben und zurückziehen. Besucher sehen bis zur Freigabe die bisherige Fassung.
- Freigabe: Autor, einreichende Person und alle, die an der Arbeitsfassung mitgearbeitet haben, können sie nicht selbst freigeben. Die Freigabe gilt nur für den Stand, den der Editor zeigt.
- Vorschau: Die Arbeitsfassung lässt sich im Editor ansehen und über Vorschau-Links weitergeben, je Sprache. Der Link endet mit der Arbeitsfassung.
- Listen, Übersetzungen, Dashboard und Redaktionskalender kennzeichnen „Änderung in Prüfung“; Filter und Zähler „Zur Prüfung“ zählen sie mit.
- Hooks cms_content_draft_submitted, cms_content_draft_approved, cms_content_draft_returned, cms_content_draft_withdrawn.
- Freigabe: Neue Einstellung „Änderungen an veröffentlichten Inhalten brauchen eine Freigabe“. Konten ohne Veröffentlichungsrecht ändern veröffentlichte, geplante und private Beiträge, Seiten und eigene Einträge samt Übersetzungen dann nur über die Arbeitsfassung und reichen sie zur Prüfung ein. Bei Neuinstallationen ist sie an, nach einem Update aus.
- Freigabe: Kann nur ein Konto freigeben und ist es an der eingereichten Änderung beteiligt, bekommt es trotzdem die Mitteilung, und der Editor nennt den Weg, sie selbst zu veröffentlichen.

### Geändert
- Neue Installationen kennzeichnen externe Links in Beiträgen mit „Anzeige“ nur mit `sponsored`. Bestehende Websites behalten zusätzlich `nofollow`.
- Links auf die eigene Website, ob mit oder ohne `www`, beginnen im Editor immer mit „Folgen“.
- Speichern ohne inhaltliche Änderung legt bei Beiträgen, Seiten und Sprachfassungen keine Version mehr an und lässt das Änderungsdatum stehen.
- Jede Seite der Verwaltung hat genau eine Hauptüberschrift, die Ebenen darunter folgen ohne Sprung. Das Aussehen bleibt gleich.
- Listen der Verwaltung, das Postfach und die Sitzungsliste der Mitglieder haben bei gleichen Werten eine feste Reihenfolge.
- Kopfzeile der Verwaltung: Unter 1200 Pixel zeigt „Cache & Wartung“ nur das Symbol, unter 768 Pixel alle Knöpfe.
- Auf Websites mit mehr als 5.000 Versionen entstehen die neuen Spalten erst im Datenbank-Update.
- WordPress-Importer 3.2.5: Englische Fassungen stehen sofort in der Übersicht der Übersetzungen. Er setzt 4.5.0 voraus.
- Autosave: Bei veröffentlichten, geplanten und privaten Beiträgen landet der Zwischenstand jede Minute in der Arbeitsfassung statt alle zehn Minuten in den Versionen.
- „DE nach EN kopieren“ schreibt bei Beiträgen in die Arbeitsfassung, wenn es eine gibt.
- Die Rückfrage bei einem Speicherkonflikt nennt auch Termine, bei Beiträgen zusätzlich Kategorien und SEO-Angaben.
- Bilder und Blockvorlagen, die nur in einer Arbeitsfassung vorkommen, zählen als verwendet; beim Umbenennen einer Datei ziehen die Verweise mit.
- Editor: Speicherst du einen alten Entwurf über einen inzwischen veröffentlichten Inhalt, sagt die Rückfrage, dass er offline geht. Nach „Veröffentlichen“ bleibt er veröffentlicht.
- Eigene Einträge, Wissensdatenbank, Übersetzungen: Die Rückfrage nach einer fremden Änderung nennt gespeicherten und eigenen Status, wenn sie sich unterscheiden.
- Übersetzungen: Wurde die Sprachfassung gelöscht, während sie jemand bearbeitet, sagt das die Meldung. Der Status steht dann auf „Entwurf“, das nächste Speichern legt sie neu an.
- Übersetzungen: Ohne Freigaberecht lassen sich veröffentlichte Sprachfassungen jetzt als Arbeitsfassung bearbeiten, bisher waren sie gesperrt.
- Übersetzungen: Englische SEO-Angaben gehören zur Arbeitsfassung des Beitrags, der Seite oder des eigenen Eintrags, wenn es eine gibt, und erscheinen mit ihr.
- Übersetzungen: Löschen einer Sprachfassung nennt die Arbeitsfassung und lehnt ab, wenn das Fenster sie nicht gezeigt hat.
- Die Hinweise zur Bearbeitungssperre, die Rückfrage bei gleichzeitigen Änderungen und die Frage vor „DE nach EN kopieren“ stehen in den Sprachdateien und erscheinen auch auf Englisch.
- XLIFF: Übersetzungen zu veröffentlichten Inhalten kommen beim Einlesen in die Arbeitsfassung, auch ohne Freigaberecht. Sofort öffentlich werden sie nur mit „Auch öffentliche Fassungen ersetzen“.
- Links: Das Ersetzen eines Links ändert auch Arbeitsfassungen, die Vorschau zeigt sie als eigene Zeile.
- Import/Export: Der Bericht nennt Inhalte mit Arbeitsfassung, ebenso der SEO-Import per CSV, die Pakete der Wissensdatenbank und der WordPress-Import.
- Rechtstexte: Beim Erzeugen einer Seite nennt die Meldung eine wartende Arbeitsfassung.
- Mitgliederbereich: Angaben, die das Formular der Mitglieder nicht zeigt, kommen aus der Arbeitsfassung der Redaktion, falls es zum Entwurf eine gibt.
- Mit Freigabepflicht und ohne Veröffentlichungsrecht lassen Sammelaktionen, SEO-Seiten und SEO-Angaben per CSV veröffentlichte Inhalte stehen und verweisen auf den Editor. Paket- und WordPress-Import legen neue Inhalte als Entwurf an und ersetzen nichts Veröffentlichtes.
- Blockvorlagen: Mit Freigabepflicht ändert oder löscht ein Konto ohne Veröffentlichungsrecht keine Vorlage, die in veröffentlichten Inhalten steht.
- Einstellungen: Die Korrektur importierter Slugs steht im Audit-Log, wenn sie etwas geändert hat.
- Beiträge: Der Vergleich von Versionen nennt geänderte Linkziele, Adressen von Bildern, Videos und Einbettungen sowie ausgetauschte Blockvorlagen, auch in Tabellen und Listen.
- Übersetzungen: Beim Abschalten einer Sprache nennt die Meldung die Zahl der noch wartenden Änderungen.
- Der Vergleich von Versionen und Arbeitsfassungen zeigt Quelltext wörtlich, Text in jeder Verschachtelung, umgelegte Schalter, Bildzuschnitte, Alternativ- und Hinweistexte sowie Linkziele und Bilder in formatierten eigenen Feldern.
- Mit Freigabepflicht halten „Veröffentlichen“ und „Privat“ einmal an, wenn jemand anderes seit dem Öffnen eine Blockvorlage im Inhalt geändert hat. Die Sammelaktion lässt solche Inhalte in der Prüfung.
- Blockvorlagen: „Verwendet in“ nennt Titel nur bei Inhalten, die das Konto bearbeiten darf, von den übrigen die Anzahl.
- Texte mit vielen Blockvorlagen laden diese gemeinsam statt mit einer Datenbankabfrage je Vorlage.
- Übersetzungen: Bei einer abgeschalteten Sprache nennt die Seite diesen Grund statt einer fehlenden Berechtigung.

### Behoben
- Einstellungen: Die Nachmigration auf eine neue Domain stellt auch Sprachfassungen, Texte der Wissensdatenbank, Beschreibungen von Downloads, Blockvorlagen und Arbeitsfassungen um.
- SEO: Die `robots.txt` sperrt die öffentlichen CSS- und JS-Dateien unter `/cache/optimized-assets/` nicht mehr, Suchmaschinen sehen die Seiten damit wieder mit Design. Das Datenbank-Update berichtigt eine vom CMS geschriebene Datei, auch wenn sie die Sitemap einer anderen Website nennt. Bei eigenen Regeln warnt *SEO → Sitemap & robots.txt*.
- Beim Blättern durch Listen mit gleichen Werten konnte ein Eintrag doppelt oder gar nicht erscheinen.
- Der Versionsvergleich zeigte Absätze als geändert, wenn der Editor nur ihre internen Kennungen neu vergeben hatte.
- Brach die Datenbank beim Anlegen einer Version die Transaktion ab, wurde der Inhalt nur zur Hälfte gespeichert.
- Das Cookie-Banner fragte Tabellen ab, die erst die Cookie-Verwaltung anlegt, und schrieb deshalb Fehler ins Protokoll.
- Das Suchfeld der Listen Beiträge und Seiten versprach eine Suche nach Autoren, die es nicht gibt.
- Der Seitenname in der Kopfzeile der Verwaltung brach auf schmalen Geräten Buchstabe für Buchstabe um.
- Mehrere Bereiche unter Recht > Websites und in der Wissensdatenbank hatten für Screenreader denselben Namen.
- Beitragseditor: Nach abgelehntem Speichern und nach dem Sprachwechsel bleiben auch Ablaufdatum, Prüftermin und entfernte Schlagwörter wie eingegeben.
- Der Versionsvergleich im Beitragseditor lässt sich mit der Tastatur scrollen.
- Beiträge und Seiten ohne eigene Sitemap-Häufigkeit zeigten im Editor „always“ und speicherten es beim nächsten Mal mit. Vorgabe ist jetzt „monthly“ für Beiträge und „weekly“ für Seiten.
- „DE nach EN kopieren“ bei Beiträgen und „Übersetzung anlegen“ überschrieben englischen Text, den inzwischen jemand anders geschrieben hatte. Sie lehnen das jetzt ab und nennen die betroffenen Felder oder den Grund; vor dem Kopieren sichert der Editor den bisherigen Text immer als Version.
- Ablaufdatum, Wiedervorlage und „Als geprüft markieren“ bleiben stehen, wenn das Speichern einer Seite oder eines Wissenseintrags abgelehnt wird.
- Beitragseditor: Nach abgelehntem Speichern bleiben ungültige Eingaben in eigenen Feldern und bei der Kennzeichnung „Anzeige“ zum Korrigieren stehen.
- Speichern unter Einstellungen → Allgemein setzte Editorwahl, Standardstatus und Permalinks auf den Standard zurück.
- Die Eingabetaste in den Inhalts-Einstellungen löste die Slug-Reparatur aus.
- Ein Button mit einer Adresse der eigenen Website wie `/kontakt` verlor sie beim Speichern und fehlte dann auf der Website.
- Im Editor ausgeschnittene oder kopierte Blöcke verloren beim Einfügen die Kennzeichnung ihrer Links.
- Seiten: „DE nach EN kopieren“ beachtet die Bearbeitungssperre und ersetzt keine englischen Texte, die jemand seit dem Öffnen geändert hat.
- Seiten: „Bearbeitung übernehmen“ funktioniert ohne JavaScript, Eingaben bleiben stehen.
- Seiten: Die Rückfrage bei gleichzeitigem Bearbeiten nennt alle abweichenden Einstellungen beim Namen, auch abgewählte Kästchen.
- Übersetzungen: „Übersetzung anlegen“ behält einen vorhandenen englischen Auszug und belegt keine Bearbeitungssperre.
- Eigene Einträge: SEO-Angaben einer Sprachfassung (Meta-Titel, Beschreibung, Canonical, Vorschau für soziale Netzwerke) wirken auf der Website.
- Beiträge und Seiten: Ein geleertes „Inhalt aktualisiert am“ bleibt nach einem abgelehnten Speichern leer.
- Wissensdatenbank: Priorität und Links pro Seite stehen nach einem abgelehnten Speichern so da, wie sie eingegeben wurden.
- Wissensdatenbank: Wird das Speichern eines aktiven Eintrags abgelehnt, bleiben die Eingaben im Editor stehen.
- Übersetzungen: Neue Block-Kennungen in Spalten und anderen verschachtelten Blöcken melden keine Übersetzung mehr als veraltet.
- Medien: Bilder, die nur in der Arbeitsfassung eines Wissensdatenbank-Eintrags oder einer Übersetzung stehen, gelten als verwendet.
- Suche: Zahlen in italienischen Texten schreiben keine Meldung „Deprecated“ mehr ins PHP-Protokoll.
- Downloads: Ein Abruf verschiebt das Änderungsdatum des Downloads nicht mehr.
- Links: Beim Ersetzen überschreibt ein gleichzeitiges Speichern den Text nicht mehr.
- Import/Export: Vor dem Überschreiben einer Sprachfassung entsteht eine Version.
- Editor: Ein Block, den der Editor nicht kennt, etwa von einem abgeschalteten Plugin, bleibt beim Bearbeiten erhalten und erscheint als Platzhalter. Bisher ersetzte ihn ein leerer Absatz.
- Übersetzungen: Verschwindet die englische Fassung, während jemand ihre SEO-Angaben bearbeitet, bleiben die Eingaben mit der Meldung stehen.
- Neue Blockvorlagen bekommen keine Nummer mehr, die schon in einem Inhalt steht.
- Seiten in weiteren Sprachen fragen die Datenbank nicht mehr für jeden Menülink einzeln ab. Die Zahl der Abfragen hängt nicht mehr von der Größe der Menüs ab; bei 17 Menülinks sinkt sie auf der englischen Blog-Übersicht von 50 auf 23.
- Editor: Rückgängig, Wiederholen, Kopieren und Ausschneiden behalten Überschriften, Einstellungen und Blöcke abgeschalteter Plugins, auch in Spalten und Akkordeons. Was sich nicht einfügen lässt, nennt eine Meldung.
- Editor: Blöcke in älterer Schreibweise, deren Art in `name` steht oder nur aus den Daten hervorgeht, werden nicht mehr zu leeren Absätzen.
- Beitrags- und Seiteneditor lassen sich auf schmalen Bildschirmen nicht mehr waagrecht verschieben, auch mit vielen Sprachen.

### Sicherheit
- Editoren für Beiträge, Seiten, Wissensdatenbank und Einträge: Werte eigener Felder, die nur eine andere Rolle bearbeiten darf, lassen sich nicht mehr aus dem Formular erschließen.
- Der Versionsvergleich von Beiträgen und Seiten zeigt solche Werte nicht mehr, auch nicht bei abgeschalteten oder gelöschten Feldern. Er meldet nur, dass sich weitere Felder geändert haben.
- Datenschutz: Datenauskunft und Kontolöschung berücksichtigen Downloads und Download-Versionen (angelegt, geändert, in den Papierkorb gelegt).
- Akkordeons werden beim Speichern bereinigt wie andere Blöcke. Das Mitgliederprofil entfernt daraus auch Plugin-Blöcke in älterer Schreibweise.
- Der Nutzungsindex der Blockvorlagen kennt Akkordeons und ältere Schreibweisen. Er wird nach dem Update einmal neu aufgebaut.

## [4.4.6] - 2026-12-30

### Hinzugefügt
- Vollsicherungen enthalten auch die privaten Dateien: geschützte Downloads, Rechnungen, Anhänge aus Formularen und Forum, Medien-Papierkorb. Sie liegen in einem eigenen Archiv.
- Warnung vor überschriebenen Änderungen jetzt auch bei Tabellen, Hub-Sites und Templates, Menüs, Wissensdatenbank, Block-Vorlagen, Übersetzungen, Fachglossar und eigenen Inhaltstypen. Die Eingaben bleiben stehen, „Trotzdem speichern“ überschreibt erst nach Rückfrage.
- Import/Export überträgt SEO-Angaben (noindex, Canonical, Social-Angaben, Fokuswort) sowie Ablauf- und Wiedervorlagedatum.
- *Pakete → Einstellungen*: nie bezahlte Bestellungen nach einer Frist löschen. Ab Werk aus.
- *Bestellungen → Paket zuweisen*: Kontensuche bei mehr als 500 Konten.
- Cookie-Manager: eigene Felder für englische Texte.
- Sitemap: öffentliche Downloads und ihre Übersicht.
- Zwei Alarme: ein Abo ließ sich beim Zahlungsanbieter nicht beenden, und eine Erstattung passt zu keiner Bestellung.
- Hook `cms_modules_updated` nach dem Speichern der Modulschalter.

### Geändert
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

### Entfernt
- *Pakete → Einstellungen*: Testphase, Kündigungsfrist, Rechnungspräfix und nächste Rechnungsnummer. Die Felder hatten nie eine Wirkung, der Nummernkreis steht unter *Rechnungen*.

### Behoben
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

### Sicherheit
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

**Upgrade-Hinweise**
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

## [4.4.5] - 2026-12-30

### Hinzugefügt
- Beitrags-Tags und SEO-Audit: Suche und Seiten, im SEO-Audit zusätzlich ein Filter nach Bewertung.
- Fehlerberichte aus dem Adminbereich werden nach 90 Tagen gelöscht (*Datenaufbewahrung → Fehlerberichte*).
- Selbstauskunft: Liste der eigenen hochgeladenen Dateien.

### Geändert
- Benutzergruppen: Der Dialog lädt die Mitglieder seitenweise und findet weitere Benutzer über eine Suche. Gespeichert werden nur die Änderungen.
- Wissensdatenbank, Analyse, Meta-Daten, Schema und Inhaltsänderungen laden bei vielen Inhalten deutlich schneller.
- Theme `cms-default` 1.3.2: weiße Schrift auf Schaltflächen steht auf einem dunkleren Akzent.

### Entfernt
- Ungenutzter Code: ein altes Analyse-Modul, zwei alte Ansichten für DSGVO-Anträge sowie Methoden, Variablen und Konstanten ohne Verwendung.

### Behoben
- Benutzergruppen mit sehr vielen Mitgliedern: Beim Speichern gingen Mitglieder verloren, wenn das Formular mehr Felder enthielt als PHP annimmt (`max_input_vars`, meist 1.000).
- *Analyse*: Die Absprungrate lag unabhängig von den Besuchen nahe null.
- Pakete tragen je Version einen eigenen Zeitstempel. Beim Hochladen per `rsync` oder FTP blieben sonst Dateien der Vorversion liegen, wenn beide Releases vom selben Tag stammten.
- Slug-Felder bei Gruppen, Feed-Kategorien und Newsletter prüften Eingaben im Browser nicht, weil aktuelle Browser das Muster als ungültig verwarfen.
- Barrierefreiheit im Adminbereich: Tabellenspalten für Auswahl und Aktionen haben eine Bezeichnung für Screenreader. Warnhinweise und Uhrzeiten im Redaktionskalender sind besser lesbar.

### Sicherheit
- Die PHP-Version steht nicht mehr in den Antworten (`X-Powered-By`), auch unter nginx.

**Upgrade-Hinweise**
- Keine Schemaänderung (v30). Beim Update von 4.3.x gelten die Hinweise zu 4.4.0.
- Wer eigene Skripte an `/admin/groups` sendet: `member_ids[]` entfällt. An seine Stelle treten `member_add` und `member_remove` mit durch Komma getrennten Kennungen.

## [4.4.4] - 2026-12-30

### Hinzugefügt
- *Recht → Auskunft & Löschen → Anfrage erfassen*: DSGVO-Anfragen eintragen, die per E-Mail, Post oder Telefon kamen. Die Frist zählt ab dem Eingang.
- *Bestellungen → Aktive Zuweisungen → Abo beenden*: beendet ein Abo sofort, eine wiederkehrende Zahlung beim Anbieter ebenfalls. Action `cms_subscription_ended`.
- *E-Mail → Warteschlange*: endgültig fehlgeschlagene Mails einzeln oder alle erneut senden oder löschen.
- *Startseite → Inhalte*: vorhandene Kacheln bearbeiten statt nur löschen und neu anlegen.
- Mitgliederbereich unter `/en/member/…`, bisher eine Fehlerseite. Links und Formulare behalten die Sprache.

### Geändert
- Mailversand: Lehnt der Server die Zugangsdaten ab, stoppt der Lauf und alle Mails bleiben ohne gezählten Versuch in der Warteschlange. Vorübergehende Ablehnungen (Greylisting) werden später erneut versucht.
- KI-Einstellungen: Fehlermeldungen nennen die Ursache, etwa einen falschen Schlüssel oder ein erreichtes Limit. Die *Aufbewahrung* gilt jetzt täglich über den Cron, mindestens 31 Tage.
- `update:check` endet mit Exit 1 und `update_source_unreachable`, wenn keine Update-Quelle antwortet. Bisher meldete der Befehl „aktuell“.
- Ausgeführte Löschanträge bleiben als Nachweis ohne Angaben zur Person stehen. Alle erledigten DSGVO-Anträge verlieren diese Angaben nach drei Jahren.
- Selbstauskunft: zusätzlich Anzeigename und letzte Anmeldung.
- Pakete mit Bestellungen und Bestellungen mit gültiger Rechnung lassen sich nicht mehr löschen.
- Kommentare: Sammelaktionen bis 200 Einträge. Darüber lehnt das CMS ab, statt still zu kürzen.

### Entfernt
- Schalter ohne Wirkung: *Logging-Modus* und *Fehlerkontext speichern* (KI), *Interne Willkommensnachricht* (Mitglieder-Dashboard) und der abgeschaltete Sitemap-Ping an Google und Bing.

### Behoben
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

### Sicherheit
- Ein Tippfehler in *Erlaubte externe Domains* (Downloads) oder *Erlaubte Domains* (SSO) leerte die Liste und hob damit die Beschränkung auf. Die bisherige Liste bleibt jetzt bestehen.

**Upgrade-Hinweise**
- Keine Schemaänderung (v30). Beim Update von 4.3.x gelten die Hinweise zu 4.4.0.
- *Erlaubte externe Domains* und *Erlaubte Domains* einmal prüfen. Eine leere Liste erlaubt alle Domains.
- Wer `update:check` in eigenen Skripten auswertet, berücksichtigt den Exit-Code 1.

## [4.4.3] - 2026-12-30

### Hinzugefügt
- Fehlerschutz für Plugins: Stürzt ein Plugin beim Laden ab, läuft die Seite ohne es weiter. Sperrt es Website oder Adminbereich, pausiert es sich selbst. Es behält seine Einstellungen; *Plugins → Fortsetzen* lädt es wieder. Alarm `plugin.paused`.
- Abgesicherter Modus unter `/cms-emergency`: zwei Stunden ohne Plugins, nur für die eigene Sitzung. Sperrt ein Plugin die Anmeldung, kommt ein Einmal-Link per Mail. Auf der Konsole `plugin:list`, `plugin:pause`, `plugin:resume` und `plugin:emergency-link`, im Notfall `CMS_SAFE_MODE` in `config/app.php`.
- *Sicherheits-Audit → Dateien gegen das Release prüfen*: vergleicht alle Dateien des CMS mit den Prüfsummen im Paket und meldet geänderte, fehlende und fremde ausführbare Dateien. Läuft täglich über den Cron, auf der Konsole mit `files:verify`.
- *Diagnose → Assets*: Stückliste der mitgelieferten Bibliotheken (SBOM) als CycloneDX 1.6, auf der Konsole mit `sbom:export`.
- Mail bei der Anmeldung von einem neuen Gerät, einstellbar für niemanden, alle Rollen außer *Mitglied* oder alle Konten. Der Mitgliederbereich zeigt die bekannten Geräte unter *Sicherheit*.
- KI-Hilfe im Editor eigener Inhaltstypen: Kurztext vorschlagen, Kurztext überarbeiten, aus dem Deutschen ins Englische übersetzen, jeweils mit *Rückgängig*.
- KI-Hilfe für weitere Rollen: Unter *KI-Einstellungen → KI für weitere Rollen* bekommt jede Rolle ein eigenes Tageskontingent. Ohne Kontingent bleibt die KI für sie zu.

### Geändert
- Neue Passwörter werden mit bekannten Datenlecks verglichen und dort gefundene abgelehnt. Das CMS sendet dafür fünf Zeichen eines Prüfwerts an `api.pwnedpasswords.com`, nie das Passwort. Antwortet der Dienst nicht, gilt das Passwort. Abschaltbar in der Passwort-Richtlinie.
- KI-Übersetzung: Ist das Kontingent verbraucht, sagt die Meldung das.

### Sicherheit
- LDAP-Anmeldung: Fehlversuche mit einem Verzeichnisnamen verzögern nicht mehr die Anmeldung eines lokalen Kontos mit demselben Namen.

**Upgrade-Hinweise**
- Keine Schemaänderung (v30). Beim Update von 4.3.x gelten die Hinweise zu 4.4.0.
- Neues Cookie `cms_known_device` nach der Anmeldung und neue Verbindung zu `api.pwnedpasswords.com`: beides in Datenschutz- und Cookie-Hinweise aufnehmen oder in den Sicherheitseinstellungen abschalten.
- Eigene Änderungen an Dateien des CMS meldet die Dateiprüfung nach dem ersten Lauf. Gewollte Änderungen dort bestätigen.
- Das Recht `use_ai_*` allein öffnet nach dem Update keine KI-Funktion, dafür braucht die Rolle ein Kontingent.

## [4.4.2] - 2026-12-30

### Hinzugefügt
- *SEO → Analysen*: Google Consent Mode v2. GA4 und Tag Manager erfahren, welchen Kategorien ein Besucher zugestimmt hat. Vor der Einwilligung geht weiterhin nichts an Google.
- *Inhaltstypen → Strukturierte Daten*: Einträge als Standort, Termin, Stelle oder Produkt für Suchmaschinen auszeichnen. Die Angaben kommen aus eigenen Feldern oder festen Werten; der Editor zeigt, was fehlt. Filter `cms_entry_schema`.
- *SEO → Interne Links*: Inhalte, auf die nichts verlinkt, mit passenden Textstellen in anderen Inhalten.
- Editoren von Beiträgen, Seiten und Einträgen: Karte *Passende interne Links* mit Vorschlägen zum Text. Die Suche läuft auf dem eigenen Server.
- *Übersetzungen → Fachglossar*: feste Übersetzungen und Namen, die unübersetzt bleiben, für Übersetzungsdienst und KI-Übersetzung. Import und Export als CSV.
- *Übersetzungen → Übersetzungsbüros (XLIFF)*: Texte als XLIFF 1.2 ausgeben und übersetzt wieder einlesen. Neue Fassungen werden Entwürfe, öffentliche Texte ersetzt der Import nur auf Wunsch.

### Geändert
- Tag Manager: Erlaubt ein Besucher nur *Marketing*, bleibt die Statistik im Container verweigert. Wer das nicht will, schaltet *Google Consent Mode v2* unter *SEO → Analysen* ab.

**Upgrade-Hinweise**
- Keine Schemaänderung (v30). Beim Update von 4.3.x gelten die Hinweise zu 4.4.0.
- Bestehende Inhaltstypen bleiben allgemeine Seiten, bis unter *Strukturierte Daten* eine Art gewählt ist.

## [4.4.1] - 2026-12-29

### Hinzugefügt
- *Medien → Bild bearbeiten*: Fokuspunkt je Bild. Schneidet das Theme ein Bild zu, bleibt diese Stelle sichtbar. `cms-default` und die Inhaltsblöcke beachten ihn, andere Themes ergänzen `object-position: var(--cms-focus, 50% 50%)`.
- *Medien → Bild bearbeiten*: Bilder frei oder in festem Seitenverhältnis zuschneiden, als neue Datei oder anstelle des Originals.
- *Medien → Datei ersetzen* für jede Datei, bisher nur für Beitragsbilder. Name, Adresse und alle Verweise bleiben, Bildgrößen, WebP und AVIF entstehen neu.
- Große Dateien werden in Teilstücken hochgeladen, auch über die Grenzen von PHP hinaus. Nach einem Verbindungsabbruch geht der Upload weiter, wo er aufgehört hat. Gilt für Mediathek und Mitgliederbereich.
- *KI-Dienste*: Vorschläge für Alternativtexte in der Mediathek. Ab Werk aus; gespeichert wird nur, was jemand übernimmt.
- REST-API: Fokuspunkt je Datei als `focus`. Export und Import nehmen ihn mit. Helfer `MediaPresentation::focusForUrl()` für Themes.

### Geändert
- *Medien → Einstellungen*: „Maximale Dateigröße“ reicht bis 2048 MB, bisher 256 MB.
- Bilder, für die der Arbeitsspeicher nicht reicht, werden beim Upload mit einem Hinweis abgelehnt.

### Behoben
- Nach dem Ersetzen eines Bildes zeigten die erzeugten Größen, WebP- und AVIF-Fassungen weiter das alte Bild.
- Browser zeigten ein ersetztes Bild bis zu 31 Tage lang in der alten Fassung.
- Ein Bild mit anderem Seitenverhältnis erschien nach dem Ersetzen in Inhalten verzerrt.
- Dateigröße und Dateityp in der Mediendatenbank blieben nach dem Ersetzen auf dem alten Stand.
- Breite Dialoge im Adminbereich waren auf 600 Pixel begrenzt.

**Upgrade-Hinweise**
- Keine Schemaänderung (v30). Beim Update von 4.3.x gelten die Hinweise zu 4.4.0.

## [4.4.0] - 2026-12-29

### Hinzugefügt
- *Bausteine → Eigene Felder*: Feldgruppen mit 32 Feldtypen für Beiträge und Seiten, Pflichtfelder, Hilfetexte, Sichtbarkeit, Suche und Export je Feld. Dabei sind Galerie, Datei, Einbettung, Farbe, Symbol, Schieberegler, Reiter, Akkordeon und Verweise auf Inhalte, Kategorien, Benutzer, Formulare und Tabellen. Werte bleiben bei Speichern, Autosave, Revision, Papierkorb, Wiederherstellen, Export und Import erhalten.
- *Eigene Felder*: Standardwert, Platzhalter, Vor- und Nachsatz und Breite je Feld, Anzeige unter Bedingungen, Gruppen nur für bestimmte Kategorien, Vorlagen oder Rollen. Bilder und Dateien kommen aus der Mediathek.
- *Bausteine → Inhaltstypen*: eigene Sammlungen neben Beiträgen und Seiten mit Menüpunkt, zwei Rechten je Typ, Übersicht und Einzelansicht (DE/EN), Freigabe mit Vorschau-Link, Fassungen, Papierkorb, Suche, Sitemap, eigenen Feldern sowie Export und Import. Themes überschreiben die Ausgabe mit `content-types/<schlüssel>/archive.php` und `single.php`.
- *Formulare*: neue Vorlagen für Angebot, Rückruf und Termin, Support, Feedback, Bewerbung, Sicherheitslücke, Auskunft und Löschung (DSGVO), Widerruf und Kündigung, mit Texten in Deutsch und Englisch und eigener Löschfrist. Neue Formulare starten inaktiv.
- **Widerrufs- und Kündigungsfunktion:** Ist eines der beiden Formulare aktiv, steht auf jeder Seite „Vertrag widerrufen“ oder „Verträge hier kündigen“, ohne Anmeldung. Der Eingang wird sofort mit Vorgangsnummer, Datum und Uhrzeit bestätigt und der Bestellung zugeordnet; Bestellung und Abo ändert nur der Admin. Die Vorlagen sind keine Rechtsberatung, die Texte bitte anwaltlich prüfen lassen.
- *Formulare*: bedingte Anzeige je Feld, eigener Benachrichtigungstext, Mails als HTML, Empfänger nach Auswahlfeld, Warnung bei unbekannten Platzhaltern; neue Platzhalter `{case_number}` und `{received_at}`, Hook `cms_form_case_received`.
- *Backup-Einstellungen → Zeitplan*: Sicherungen der Datenbank und Vollsicherungen laufen täglich, wöchentlich oder monatlich von selbst. Jede wird geprüft, einmal pro Woche folgt eine Probe-Wiederherstellung. Alte geplante Sicherungen werden nach Anzahl und Alter entfernt, von Hand erstellte nie. Ab Werk aus.
- *Performance → Einstellungen → Ladeverhalten*: kritisches CSS je Theme und Vorlage. Die benötigten Regeln stehen im Seitenkopf, die vollen Stylesheets laden danach. Erzeugt wird stündlich oder auf Knopfdruck, nie im Aufruf eines Besuchers. Ab Werk aus, andere Themes als `cms-default` brauchen eine Freigabe.
- *Ladeverhalten*: einzelne Skripte erst bei der ersten Eingabe oder nach einer Wartezeit laden. Einwilligungen gehen vor.
- *Ladeverhalten*: Einbettungen von YouTube, Vimeo und Google Maps nur als Link ausgeben, für alle oder je Anbieter.
- *Ladeverhalten*: verlinkte Seiten vorab laden, nur für Besucher ohne Anmeldung. Konto, Bestellung, Downloads, Suche, An- und Abmelden sind ausgenommen. Ab Werk aus; Filter `cms_prefetch_blocked_segments`.
- *Font Manager*: Schriftschnitte und Zeichensätze der lokalen Schriften wählbar.
- *Datenbank-Wartung → Regelmäßig bereinigen*: alte Revisionen und abgelaufene Cache-Dateien täglich löschen. Ab Werk aus.
- Konsole `backup:run-due` für fällige Sicherungen ohne Zeitlimit des Webservers.
- Alarme `backup.stale:<typ>` (geplante Sicherung fehlt, auch wenn noch nie eine lief) und `backup.verify_failed`; Hook `cms_backup_verified`.
- Hooks `cms_after_content_entry_save`, `content_entry_deleted`, `cms_prepare_content_entry_save_payload`, `cms_content_type_saved`, `cms_content_type_deleted` und `cms_register_workflow_types`.
- Theme-Helfer `cms_custom_field()`, `cms_custom_field_html()`, `cms_custom_fields()` und `cms_custom_fields_html()`, Filter `cms_custom_fields_html`; `cms-default` gibt Gruppen mit automatischer Ausgabe unter dem Inhalt aus.
- Export/Import: neuer Typ „Eigene Felder (Definitionen)“.
- *Übersetzungen → Inhaltssprachen*: weitere Sprachen neben Deutsch und Englisch, mit eigenen Adressen (`/fr/…`), Sitemap, Suche, Feed und hreflang. Fehlt eine Fassung, antwortet die Adresse mit 404 oder leitet zur deutschen weiter, einstellbar für Beiträge und Seiten.
- *Übersetzungen*: Editor für die weiteren Sprachen mit Entwurf, Veröffentlichung, früheren Versionen und dem deutschen Text zum Vergleich.
- SEO-Angaben je Sprache: Meta-Titel, Beschreibung, Canonical und Vorschau für soziale Netzwerke, auch für Englisch; `og:locale` auf jeder Seite.
- Export und Import nehmen die Sprachfassungen von Beiträgen, Seiten und Einträgen mit. Hook `cms_after_translation_save`.
- *Übersetzungen*: Kategorien, Schlagwörter und Hub-Sites in weiteren Sprachen, bei Begriffen mit eigenem Slug und auch auf Englisch. Export und Import der Begriffe nehmen die Übersetzungen mit.
- *Übersetzungen*: Die Übersicht zeigt auch Einträge eigener Inhaltstypen.
- *SEO → Sitemap & robots.txt*: Schalter je KI-Crawler (Training, KI-Suche, Abruf auf Wunsch eines Nutzers) und eine `llms.txt` mit Links zu öffentlichen Inhalten. Ab Werk ist nichts gesperrt und die `llms.txt` aus.
- *Tabellen*: acht Vorlagen (Produkte, Leistungen, Verzeichnis, Stundenplan, Teilnehmer, Inventar, Vergleich, Statistik) mit Spaltentypen für Zahl, Preis, Datum, Bild, Link und Ja/Nein. Zahlen und Daten sortieren richtig, „Zeilen pro Seite“ gilt auch unter 20, und die Stile wirken auf allen Seiten. Tabellen ohne Vorlage behalten ihr Aussehen.
- *Tabellen*: CSV-Datei in den Editor laden, wahlweise ersetzend oder anhängend.
- Block *Video* im Block Editor: YouTube mit Shorts, Playlists und Live, Vimeo auch nicht gelistet, Dailymotion, Twitch, Wistia, Loom, TikTok und Facebook, mit Startzeit, Format und eigenem Vorschaubild. PeerTube und Microsoft Stream für Server, die unter *Performance → Einstellungen → Ladeverhalten* eingetragen sind. Vor dem Klick gibt es keine Verbindung zum Anbieter, auch nicht im Editor.
- Block *Video*: eigene Dateien mit Vorschaubild und Untertiteln (WebVTT).
- *SEO → Broken Link Checker* statt des Berichts unter *Technisches SEO*: prüft Links in Beiträgen, Seiten, Einträgen, Vorlagen, Tabellen, Hub-Sites, Menüs, Glossar, Downloads, Startseite und Weiterleitungen, in allen Sprachen. Findet auch Links auf Entwürfe, fehlende Sprachfassungen und gelöschte Dateien.
- *Broken Link Checker*: Link in allen Beiträgen, Seiten, Einträgen und Vorlagen auf einmal ersetzen, mit Vorschau und Revision, oder eine Weiterleitung anlegen.
- *Broken Link Checker*: fremde Adressen prüfen, ab Werk aus. Als defekt gelten sie erst nach drei Fehlschlägen in mindestens 24 Stunden. Filter `cms_link_is_reachable` für Plugins.
- *Übersetzungen → Übersetzungsdienst*: DeepL oder Google Translate, mit verschlüsseltem API-Schlüssel und Zeichenlimit je Monat. Ab Werk aus. Übersetzt einzelne oder bis zu zehn fehlende Fassungen als Entwurf und füllt leere Felder von Kategorien, Schlagwörtern und Hub-Sites als Vorschlag. Weitere Dienste über den Filter `cms_translation_providers`.
- *Menü-Editor*: Text und URL je Sprache. Filter `cms_menu_localized_target` für Plugins, `ThemeManager::getLocalizedMenu()` für Themes.
- **Gleichzeitiges Bearbeiten:** Beiträge und Seiten zeigen im Editor und in der Liste, wer sie gerade bearbeitet. Hat jemand inzwischen gespeichert, wird nichts überschrieben: Der Editor zeigt die Unterschiede, die eigene Fassung bleibt dort stehen. Wer sie trotzdem speichert, findet die ersetzte in den Revisionen.
- **Live-Vorschau:** Beiträge und Seiten zeigen den ungespeicherten Text auf Wunsch neben dem Editor, mit den Vorlagen des aktiven Themes und in der Breite von Smartphone oder Desktop. Die Vorschau speichert nichts; Skripte und Inhalte fremder Websites sind dort aus.
- **Verwaltete API:** *Einstellungen → API-Integrationen* gibt anderen Systemen lesenden Zugriff auf veröffentlichte Inhalte, Kategorien, Schlagwörter, Medienangaben, Suche und Sitemap-Adressen, ohne Konto. Je Integration Scopes, Inhaltstypen, Sprachen, IP-Adressen, Limit und Ablaufdatum. Anmeldung mit Client-ID und Geheimnis gegen kurzlebige Tokens oder mit festem Schlüssel. Ab Werk aus.
- `/api/v1/openapi.json` beschreibt alle Endpunkte der verwalteten API. Neues Recht `api.manage`, Hooks `cms_api_client_rejected` und `cms_api_client_changed`.
- **Downloads und Wissensdatenbank mehrsprachig:** Fassungen auf Englisch und in weiteren Sprachen unter *Übersetzungen*, mit eigenen Adressen, hreflang und SEO-Angaben. Automatische Glossar-Links führen zur Fassung der Seite. Ohne Fassung steht dort weiter der deutsche Text.
- *Eigene Felder* auch für Downloads und die Wissensdatenbank, mit Ausgabe auf der Einzelseite. Export und Import der Wissensdatenbank nehmen Felder und Sprachfassungen mit.
- Neue Testsuiten `backup-schedule`, `custom-fields`, `content-entries`, `page-loading`, `schema-v30`, `translations`, `translation-texts`, `translation-service`, `site-timezone`, `ai-crawlers`, `video`, `link-checker`, `edit-lock`, `live-preview`, `public-api` und `feature-translations`.

### Geändert
- Aufrufe von Vorschau-Links zählen nicht mehr in der Statistik.
- Die Backup-Historie behält die neuesten 200 Einträge.
- Lokale Schriften stehen in einem Block im Seitenkopf statt in je einer CSS-Datei pro Familie.
- „CSS minifizieren“ gilt auch für die Stylesheets des Core.
- *Formulare*: Auf der Spam-Stufe „Niedrig“ gilt bei Formularen mit Datei-Feld der Grenzwert für Absendungen.
- Videos laden erst beim Abspielen (`preload="none"`), ohne Vorschaubild nur ihre Maße.
- Englische Seiten bilden Titel und Beschreibung aus dem englischen Text, solange unter *Übersetzungen → SEO* nichts eingetragen ist. Die deutschen SEO-Angaben gelten dort nicht mehr.
- *Einstellungen → Zeitzone* gilt für die ganze Website, also auch für Planung, Editor, Theme, Feeds und Datenbank. Alle Zeitzonen sind wählbar. Beim Wechsel rechnet das CMS gespeicherte Zeiten um, Termine behalten ihren Zeitpunkt.
- *Einstellungen → Datumsformat* wirkt auch im Theme. Ab Werk bleibt es bei der ausgeschriebenen Form.
- Interne Menülinks führen auf englischen Seiten zur englischen Fassung, wenn es sie gibt. Bisher führten gespeicherte Menüs immer zur deutschen Seite.
- *Einstellungen → Beiträge & Sites* nennt die Editoren „Block Editor (EditorJS)“ und „Classic Editor (SunEditor)“.
- Im Block Editor wird eine eingefügte Adresse von YouTube oder Vimeo ein Video-Block statt eines Embed-Blocks. Vorhandene Embed-Blöcke bleiben, wie sie sind.
- Platzhalter für Einbettungen erscheinen auf englischen Seiten auf Englisch.
- **`cron.php` läuft nicht mehr als root.** Auf der Konsole als root gestartet führt sie keine Aufgaben aus, der Admin zeigt einen gescheiterten Cron-Lauf. Ausnahme: `define('CMS_CRON_ALLOW_ROOT', true);` in `config/app.php`.
- Theme `cms-default` 1.3.0 setzt 4.4.0 voraus.
- Hub-Sites ohne englischen Text nennen unter `/en/…` die deutsche Adresse als Canonical.

### Behoben
- Der Domainwechsel in den Einstellungen ersetzt Adressen auch in eigenen Feldern und in Einträgen eigener Inhaltstypen.
- *Mitgliederprofil*: Lehnt das Profil eine Angabe ab, bleiben die übrigen Eingaben im Formular stehen. Das Passwort ist neu einzugeben.
- Der Schalter „Lazy Loading“ wirkt auf der ganzen öffentlichen Seite; bisher ignorierten ihn Teile von Themes und Plugins.
- Vorabrufe des Browsers zählen nicht mehr als Weiterleitung, 404-Fehler, Download oder Seitenaufruf.
- Die Textfassung von HTML-Mails behält Zeilenumbrüche und zeigt Sonderzeichen lesbar.
- *Formulare*: Eigene Einwilligungstexte zeigten in Mails und Eingängen den Platzhalter `{privacy}`.
- Englische Seiten zeigten gepflegte deutsche Meta-Titel und Beschreibungen, und ein von Hand gesetzter Canonical galt für beide Sprachen.
- Veröffentlichungszeiten verschoben sich beim Wechsel zwischen Sommer- und Winterzeit um eine Stunde.
- hreflang und Sitemap urteilten verschieden darüber, ob es eine englische Fassung gibt.
- *Menü-Editor*: Angaben zum gewählten Menü waren weiß auf hellem Grund, und „Hinzufügen“ war auf mittleren Breiten abgeschnitten.
- **Mediathek:** Verwendete Dateien ließen sich umbenennen und verschieben, danach zeigten die Inhalte ins Leere. Die Sperre dafür griff nie.
- *Medien-Werkzeuge*: Der Neuaufbau des Verwendungsindex ließ das Glossar aus. Dort verwendete Dateien galten als unbenutzt.
- Der Broken-Link-Bericht meldete gültige Seiten wie `/kontakt` und `/feed`.
- **Wissensdatenbank:** Tooltips an automatisch verlinkten Begriffen erschienen in Beiträgen und Seiten nie.
- *Wissensdatenbank*: Unter `cms-default` fehlten Seitenrand, Spalten und Kartenraster auf `/kb` und `/glossar`.
- *Downloads*: Lehnt das Speichern eigene Felder ab, bleiben die Eingaben im Formular stehen.
- *SEO* und *Weiterleitungen*: Ungültige Adressen und Kennungen fielen ohne Meldung weg. Jetzt nennt die Meldung das Feld, und der bisherige Wert bleibt. Bei Weiterleitungen steht dabei, dass der Teil ab „?“ nicht zur Quelle gehört.
- Skripte konnten unter der Sicherheitsrichtlinie der Seite keine Stile per `setAttribute` setzen, zum Beispiel im klassischen Editor.
- Testhilfe `LiveSite` läuft auch mit PHP unter der Mindestversion des Releases, wie die übrigen Suiten.

**Upgrade-Hinweise**
- Läuft der Cron als root, ihn vor dem Update in die Crontab des Webserver-Benutzers umziehen (`crontab -u www-data -e`). `php cli.php check` meldet einen Lauf als root in der Zeile `cron_user`.
- Nach dem Einspielen der Dateien *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen.
- Sollen Menülinks auf englischen Seiten weiter zu einer anderen Seite führen, im *Menü-Editor* unter *Weitere Sprachen* die gewünschte URL eintragen.
- *Einstellungen → Zeitzone* prüfen: Steht dort eine andere Zone als in `config/app.php`, zeigen Editor und Website ab dem Update die Uhrzeiten dieser Zone. Geplante Beiträge erscheinen zum selben Moment wie zuvor.
- `published_at` und `post_tag_rel.sort_at` werden von `TIMESTAMP` auf `DATETIME` umgestellt. Bei Tabellen über 5.000 Zeilen übernimmt das *Updates → Datenbank*; vorher eine Sicherung anlegen.
- Schema v30: Tabellen `custom_field_groups`, `custom_fields`, `content_types`, `content_entries`, `content_entry_revisions`, `content_translations`, `content_translation_revisions`, `link_targets`, `link_usages`, `content_edit_locks`, `api_clients` und `api_client_usage`, Spalte `custom_fields_json` an Beiträgen, Seiten, ihren Revisionen, Downloads und Einträgen der Wissensdatenbank.
- *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen, damit Dateien aus dem Glossar als verwendet zählen.
- Untertitel: Sind die Einstellungen der Mediathek schon einmal gespeichert worden, dort den Dateityp `vtt` erlauben.
- Haben englische Seiten eigene Suchtitel nötig, diese nach dem Update unter *Übersetzungen → SEO* eintragen; bisher erschienen dort die deutschen Angaben.

## [4.3.11] - 2026-12-29

### Hinzugefügt
- *Performance → Medien-Optimierung → Verweise auf fehlende Bilder*: prüft alle Inhalte einschließlich englischer Fassungen, Revisionen und Hub-Sites. Gibt es eine andere Fassung des Bildes, wird der Verweis umgestellt; Originale aus der Sicherung der WebP-Konvertierung werden zurückgeholt. Bilder ohne jede Fassung nennt die Meldung mit Fundstelle. Auf der Konsole: `media:repair-references` (mit `--dry-run`).
- *Dokumentation*: Fehlt sie auf dem Server, lässt sie sich mit „Von GitHub laden“ vollständig aus dem Ordner `DOC` des Repositorys holen und später aktualisieren. Jede Datei wird gegen die Prüfsumme von GitHub geprüft, unveränderte werden nicht erneut geladen.

### Geändert
- Nach dem Update unter *Performance → Medien-Optimierung* einmal „Verweise prüfen“ und danach „Verweise reparieren“ ausführen, vorher ein Backup anlegen. Bilder, die danach als fehlend gemeldet werden, neu hochladen.
- Dateien mit sehr langen Pfaden nicht über einen Windows-Rechner kopieren: Ab 260 Zeichen einschließlich Ordner lassen viele Programme sie ohne Meldung aus.

### Behoben
- *Dokumentation*: Die Seite zeigte ohne den Ordner `DOC` nur eine Fehlermeldung. Der bisherige Abruf verlangte eine Prüfsumme in der Konfiguration und scheiterte dann an der Größe des Repositorys. Die Konstanten `CMS_DOCS_SYNC_BUNDLE_SHA256` und `CMS_DOCS_SYNC_BUNDLE_FILES` haben keine Wirkung mehr.
- *Updates* löschen den Ordner `DOC` nicht mehr.
- **Fehlende Bilder in englischen Beiträgen:** Die WebP-Konvertierung mit „Originale ersetzen“ stellte bis 4.3.6 nur den deutschen Inhalt um. Englische Fassungen zeigten weiter auf die gelöschten PNG- und JPG-Dateien. `/media-file` liefert jetzt die vorhandene WebP-Fassung; die Verweise selbst stellt die neue Reparatur um.
- *Protokolle*: Dieselbe Warnung steht höchstens einmal je Stunde in der Datei, mit der Zahl der Wiederholungen. Bisher schrieb zum Beispiel ein veraltetes Plugin bei jedem Seitenaufruf dieselben Zeilen und verdeckte alles andere. Fehler werden weiter einzeln geschrieben. Die Konstante `LOG_REPEAT_SECONDS` ändert die Zeit, `0` schaltet das ab.

## [4.3.10] - 2026-12-29

### Geändert
- Die README-Dateien nennen keine Versionen und Neuerungen mehr; beides steht nur noch hier.

### Behoben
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
- Wird ein Formular der Verwaltung abgewiesen, bleiben die Eingaben stehen, zum Beispiel eine Newsletter-Kampagne ohne Betreff. Passwörter und Schlüssel sind neu einzugeben.
- Slugs von Hub-Sites, Tabellen, Gruppen, Paketen, Cookie-Kategorien und Newsletter-Segmenten schreiben Umlaute um („Grüße“ wird `gruesse`). Überlange Slugs von Seiten und Beiträgen werden gekürzt, statt mit „Bitte Logs prüfen“ zu scheitern.
- *Medien → Einstellungen* nennt für kleine und mittlere Vorschaubilder die tatsächliche Grenze von 4000 px. Tabellenbeschreibungen verlieren bei Umbrüchen keinen Abstand mehr. *Pakete* weist darauf hin, dass Testphase und Kündigungsfrist noch nicht ausgewertet werden.
- Neue Testsuiten `frontend-assets`, `forms`, `content-publishing` und `public-abuse`.
- *Editor*: Die Vorschau zeigte Überschriften winzig, weil sie Schriftgrößen aus der Fußzeile des Themes übernahm. Jetzt zählen nur Regeln für den Inhaltsbereich.
- *Admin*: Warnmarken, etwa „302“ bei Weiterleitungen, hatten dunkle Schrift auf dunklem Grund.

### Sicherheit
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

**Upgrade-Hinweise**
- Keine Schemaänderung (v29).
- Autorenseiten unter dem Anmeldenamen sind für Gäste nicht mehr erreichbar. Eigene Links auf `/author/<name>` auf `/author/user-<id>` ändern.
- *Cookie-Manager*: Der Banner fragte bisher immer nach 182 Tagen erneut. Jetzt gilt die gespeicherte Laufzeit, in vielen Installationen 30 Tage; bei Bedarf anpassen. Der Stil steht auf „Hell“ wie bisher.

## [4.3.9] - 2026-12-28

### Hinzugefügt
- *Performance → Datenbank-Wartung*: „Alte Revisionen bereinigen“ behält je Beitrag und Seite die neuesten 20, 10 oder 5 Revisionen, zeigt vorher die Zahl der betroffenen Einträge und gibt den Platz frei. Vorher entsteht ein Datenbank-Backup.
- Die Seite zeigt Größe und Anteil der Revisionen und verlinkt bei großen Tabellen die passende Stelle zum Aufräumen.
- Neue Testsuite `performance-database`.

### Geändert
- Die Serverlast wird auf allen Performance-Seiten nur noch angezeigt und nicht mehr bewertet. Auf gemeinsam genutzten Servern ist sie dauerhaft hoch. Speicherwerte sind als Werte des Servers gekennzeichnet; eine hohe prozentuale Belegung warnt nur noch, wenn weniger als 20 GB frei sind.
- „Tabellen optimieren“ baut nur noch Tabellen neu auf, bei denen es sich lohnt (mindestens 8 MB und 10 % frei). Gibt es nichts zu tun, entsteht kein Backup.
- „Tabellen reparieren“ erscheint nur, wenn es Tabellen gibt, für die das gilt. Die doppelten Tabellenlisten sind zusammengelegt.
- Der Dialog zum Zurückspielen nennt die Folge: Alles, was seit dem Backup gespeichert wurde, geht verloren.
- Die Firewall löscht Zählzeilen des Rate-Limits (eine je Seitenaufruf, mit IP-Adresse und Browserkennung) nach 2 Stunden statt nach 7 Tagen. Sperren und Regeltreffer bleiben 7 Tage.

### Behoben
- „Revisionen“ zählte nur Seiten; die Revisionen der Beiträge fehlten, auch in der Übersicht.
- Einzelne abgelaufene Sitzungen und normale InnoDB-Reserven senkten den Wert „DB-Health“.
- Abgelaufene Einträge der Tabelle `cache` blieben dauerhaft liegen.

**Upgrade-Hinweise**
- Keine Schemaänderung (v29).
- Mit eingeschalteter Firewall schrumpft das Sicherheitsprotokoll nach dem Update innerhalb einiger Stunden. Danach schlägt *Performance → Datenbank-Wartung* die Tabelle zum Optimieren vor; erst das gibt den Platz frei.

## [4.3.8] - 2026-12-28

### Hinzugefügt
- *Diagnose → Webserver* (`/admin/webserver`): prüft alle `.htaccess`-Dateien, zeigt Fehler mit Zeilennummer und behebt sie auf Klick, einzeln oder gesammelt. Eine Liste zeigt je Ordner, ob die nötige `.htaccess` vorhanden ist.
- Der Webserver wird erkannt oder von Hand gewählt: Apache, LiteSpeed, OpenLiteSpeed, nginx, nginx vor Apache, IIS, Caddy. Für nginx und Caddy zeigt die Seite fertige Regeln, für IIS legt sie eine `web.config` an oder ergänzt sie.
- Fehlende Sperren und Weiterleitungen in der Haupt-`.htaccess` werden ergänzt, eigene Regeln bleiben stehen.
- Vor jeder Änderung entsteht eine Sicherung unter `private/htaccess-backups/`. Danach ruft das CMS die Website auf und nimmt die Änderung zurück, wenn sie neu mit einem Serverfehler antwortet.
- Live-Prüfung: ruft in jedem geschützten Ordner kurz eine Testdatei über die Adresse der Website ab und zeigt, ob die Sperren wirklich greifen.
- Tipps für das Kundencenter von Hostinger, IONOS, Hetzner, SiteGround, STRATO, Host Europe, DomainFactory, ALL-INKL, netcup, Mittwald, webgo und OVHcloud, jeweils mit Link zur Hilfeseite.
- Neue Testsuite `webserver-config`; mit installiertem Apache, nginx und PHP-FPM prüft sie gegen die echten Server.

### Behoben
- Die mitgelieferte `.htaccess` enthielt `BrotliCompressionQuality`. Apache erlaubt die Direktive nur in der Server-Konfiguration und antwortete mit aktivem `mod_brotli` auf jede Anfrage mit 500. Die Zeile ist entfernt, die Brotli-Komprimierung bleibt aktiv.

**Upgrade-Hinweise**
- Keine Schemaänderung (v29). Das Update ersetzt die `.htaccess` im Hauptordner; eine angepasste Fassung bleibt als `.htaccess.bak-<Version>` liegen.
- Nach dem Update *Diagnose → Webserver* öffnen und die Live-Prüfung starten.

**Bekannte offene Punkte**
- Die Regeln für IIS sind nicht auf einem echten IIS getestet. Die Hoster-Tipps beruhen auf den Hilfeseiten der Anbieter (Stand 28.12.2026).

## [4.3.7] - 2026-12-28

### Hinzugefügt
- *Performance → Medien-Optimierung*: „Batch konvertieren“ verarbeitet alle offenen Bilder und teilt sie selbst in Batches auf (Standard 25, höchstens 200 Bilder je Batch). Die Seite zeigt Fortschritt und Batch („Batch 3 von 12“); der Lauf lässt sich pausieren, fortsetzen und abbrechen. Wird die Seite geschlossen, setzt der stündliche Cron den Auftrag fort. Neuer Auftragstyp `media_webp` (`Media\WebpConversionService`), Schritte über `/admin/media-tools-api` (`job=webp`, verlangt zusätzlich `manage_settings`).
- Zwei neue Kennzahlen neben „Konvertierbare Bilder“: „Mit WebP-Fassung“ und „Übersprungen“ mit Gründen (WebP wäre nicht kleiner, animiertes GIF, gleichnamiges Bild mit anderer Endung, nicht lesbar oder zu groß). Übersprungene Bilder werden erst wieder verarbeitet, wenn sich die Datei ändert oder „Übersprungene Bilder erneut versuchen“ gewählt ist.
- Neue Testsuite `webp-conversion` (Bestand, Batches, Ersetzen mit Verweisen, Zurückrollen, Abbruch, Cron).

### Geändert
- **WebP-Konvertierung ohne „Originale ersetzen“** legt nur noch WebP-Dateien neben die Originale und ändert keine Inhalte. Das CMS liefert sie über `<picture>` aus. Bis 4.3.6 wurden dabei auch die Verweise auf WebP umgestellt.
- **Mit „Originale ersetzen“** werden Verweise zusätzlich in englischen Inhalten und Auszügen, Hub-Sites, Downloads, Formularen, Bausteinen, Knowledgebase, Landing-Bereichen, Theme-Einstellungen und Revisionen umgestellt, auch in der Form `/media-file?path=…`. Bereits konvertierte Originale gehören zum Lauf. Steht ein Bild an einer Stelle, die nicht umgestellt wird (Einstellungen, Benutzerprofile, Newsletter, Plugins), bleibt das Original, und der Lauf nennt die Stelle.
- Das Zurückrollen einer WebP-Konvertierung läuft ebenfalls als Auftrag in Batches. Das Rollback-Manifest entsteht je Bild vor der Änderung, auch ein abgebrochener Lauf lässt sich zurückrollen. Manifeste bis 4.3.6 funktionieren weiter.
- „Tabellen reparieren“ meldet bei reinen InnoDB-Datenbanken „Keine Reparatur nötig“ statt eines Fehlers.

### Behoben
- „Konvertierbare Bilder“ blieb nach jeder WebP-Konvertierung gleich: Die Zahl enthielt auch Bilder, die schon eine WebP-Fassung hatten. Sie zählt jetzt nur noch Bilder ohne aktuelle Fassung.
- Ab dem zweiten Aufruf von „Batch konvertieren“ kam kein Bild mehr dazu („Keine geeigneten Bilder …“), weil jeder Lauf wieder bei den ersten Dateien begann und bereits konvertierte ins Limit zählten.
- Beim Umstellen der Verweise wurden auch gleichnamige Bilder anderer Ordner und Adressen fremder Websites geändert. `media.filepath` bekam den Vorsatz `uploads/`, dadurch ging der Alt-Text verloren.
- Die Konvertierung brach auf Installationen ohne die Tabelle `seo_meta` ab.
- Die Konvertierung wandelte animierte GIFs in ein Standbild um, beachtete die EXIF-Ausrichtung und die Pixelgrenze nicht und ließ `bild.jpg` und `bild.png` dieselbe WebP-Datei überschreiben. Nach dem Ersetzen lieferte der Seiten-Cache weiter das entfernte Original aus.
- Die Erkennung animierter GIFs übersah kurze Animationen ohne Schleifenangabe und Animationen mit großem ersten Bild; das betraf auch AVIF.
- „Bibliothek“, „WebP-Dateien“ und „Fehlende Alt-Texte“ unter *Performance → Medien-Optimierung* zählten nur Datenbankeinträge statt der vorhandenen Dateien. Erzeugte Größen und WebP-Fassungen gelten nicht als Bilder ohne Alt-Text; der Wert „Medien-Health“ kann dadurch sinken.
- Der Medienjob unter *Medien → Einstellungen* behielt WebP-Dateien, die größer waren als das Original, und erneuerte die WebP-Fassungen der Vorschaubilder nicht.
- *Performance → Medien-Optimierung* las bei jedem Aufruf die Maße aller Bilder; jetzt nur noch die der zehn größten.

**Upgrade-Hinweise**
- Keine Schemaänderung (v29). Nach dem Einspielen der Dateien das Datenbank-Update ausführen (`php cli.php schema:update --backup` oder *System → Updates → Datenbankschema*).
- Wer von 4.3.5 oder älter kommt, beachtet zusätzlich die Upgrade-Hinweise zu 4.3.6.
- Sicherungen ersetzter Originale liegen unter `cache/performance-webp-backups/` und belegen weiter Speicherplatz. Erst löschen, wenn kein Zurückrollen mehr nötig ist.

**Bekannte offene Punkte**
- Beim Upload entsteht nur für das Original sofort eine WebP-Fassung, nicht für die Größen `-small` bis `-banner`. Diese zählen bis zum nächsten Lauf als konvertierbar.

## [4.3.6] - 2026-12-28

### Hinzugefügt
- Passkey als zweiter Schritt der Anmeldung: Die Seite `/mfa-challenge` bietet jetzt neben dem Code der Authenticator-App bzw. einem Backup-Code eine Passkey-Abfrage an. Erlaubt sind nur Passkeys des Kontos, die mit Gerätesperre (PIN, Fingerabdruck, Gesichtserkennung; User Verification) registriert wurden; die Abfrage verlangt die Gerätesperre, gilt fünf Minuten und nur einmal. Fehlversuche zählen wie beim Code in die Grenzen je IP und je Konto. Audit `mfa_passkey_success` bzw. `mfa_verification_failed` mit `method: passkey` (AUTH-01).
- Audit-Eintrag `passkey_registration_failed` und Protokoll (Kanal `passkey`), wenn eine Passkey-Registrierung nicht geprüft oder nicht gespeichert werden kann (AUTH-03).
- Neue Berechtigung `invoices.manage` für das Erstellen von Rechnungen, Storno-Rechnungen und den erneuten Versand von Rechnungsmails. Sie steht in der Rollenverwaltung in der Gruppe *payments* und ist für Administratoren automatisch vorhanden (ACCESS-06).
- Schema v29: Neue Indizes für das Autorenarchiv (`posts`: Autor, Status, Veröffentlichungsdatum), die Kommentarliste eines Beitrags (`comments`: Beitrag, Status, Datum), das Tag-Archiv (`post_tag_rel`: Schlagwort, Sortierdatum) und die Suche nach Bildpfad (`media.filepath`, 191 Zeichen) sowie die neue Spalte `post_tag_rel.sort_at`. Das Schema wird dabei nur erweitert, keine Spalte und kein Index wird entfernt (THEME-15).
- Schema v29: Einmalige Datenübernahmen mit Marken in den Einstellungen (`schema_v29_published_at`, `schema_v29_legacy_tags`, `schema_v29_tag_sort_at`, `schema_v29_visitor_keys`). Die Integritätsprüfung meldet offene Übernahmen, und das Datenbank-Update holt sie nach.
- Schlagwörter, die nur in der alten Freitextspalte eines Beitrags stehen (ältere Versionen und Importe), werden beim Update zu echten Schlagwörtern mit Zuordnung. Vorhandene Schlagwörter werden über den Slug erkannt und nicht umbenannt.
- Beiträge, die Startseite, `/blog` sowie Kategorie- und Schlagwortarchive senden ETag und Last-Modified und beantworten wiederholte Aufrufe mit unverändertem Stand mit 304 ohne Inhalt. Browser, Reverse-Proxy und CDN laden die Seite dann nicht erneut; geänderte Inhalte, neue Veröffentlichungen und Änderungen an Menüs, Theme oder Einstellungen liefern sofort neue Validatoren. Bei Listen gehört die Abfrage (Seite, Suchbegriff) zum ETag. Unbekannte Archive und Seiten jenseits der letzten antworten weiter mit 404, auch auf `If-None-Match: *`. Angemeldete Besucher erhalten keine Validatoren (PERF-06).
- Neuer Filter `cms_csrf_exempt_public_routes`: Plugins nennen öffentliche Routen, die ohne das Formular-Token des Cores auskommen. Die Ausnahme gilt nur für den genannten Pfad und nur, wenn der Prüfer des Plugins die Anfrage bestätigt, etwa über eine eigene Signatur (REFS-24).
- Neuer Filter `cms_plugin_admin_page_fallback`: Plugins liefern eine Adminseite unter `/admin/plugins/<plugin>/<seite>` ohne eigenen Menüeintrag (REFS-24).
- Datenbankschicht: `Database::prefixedTableNames()`, `Database::prefixLikePattern()`, `Database::hasTablePrefix()` und `Database::escapeLike()` liefern bzw. prüfen die Tabellen dieser Installation; das LIKE-Muster maskiert `_` und `%` im Präfix für `LIKE ? ESCAPE '!'` (INJECT-02, INJECT-04).
- `cms_escape_like($wert, '!')` akzeptiert ein eigenes Escape-Zeichen für Abfragen mit `ESCAPE '!'`, die unabhängig vom `sql_mode` gleich wirken. Ohne zweites Argument maskiert die Funktion wie bisher mit Backslash (INJECT-04).
- `backup:restore` meldet übersprungene fremde Tabellen als Warnung und in `data.skipped_tables` (INJECT-01).
- Vorabprüfung und Warnzentrale melden eine beim Core-Update gesicherte, angepasste `.htaccess` (`.htaccess.bak-<Version>`, Prüfzeile `htaccess_backup`, Code `htaccess_customized`), bis die Sicherung gelöscht ist (UPD-01).
- Neue Datei `core/core-root-entries.json`: Liste der Einträge, die im CMS-Verzeichnis zum Core gehören (`entries`, früher ausgelieferte unter `obsolete`) (UPD-01).
- Läuft `cron.php` als root, protokolliert das CMS eine Warnung, `php cli.php status` und `check` zeigen sie (Prüfzeile `cron_user`, Code `cron_as_root`, Feld `last_root_run_at`), und es wird der Alarm `cron.as_root` (Warnung) ausgelöst; ein späterer Lauf als anderer Benutzer gibt Entwarnung. Das gilt auch für einen Lauf, der bei belegter Lauf-Sperre nur die Mail-Queue verarbeitet. Neue Hooks `cms_cron_ran_as_root` und `cms_cron_ran_as_user` (UPD-04).
- Installer: Vor einer Neuinstallation über das Web (`install.php` bei bestehender Installation, Schritte 2 bis 5) fragt der Installer das Passwort des angemeldeten Admins erneut ab; die Bestätigung gilt 15 Minuten (UPD-02).
- Release-Werkzeug `build-public.php`: Optionen `--no-full` (Marketplace-Upload ohne Vollpaket) und `--release-dir=<ordner>` (UPD-08).
- Konsolenbefehl `media:repair-paths` (mit `--dry-run`): verschiebt Editor.js-Bilder, Editor.js-Dateien und Theme-Logos, die bis 4.3.5 bei eingeschalteten Datumsordnern im falschen Ordner landeten, an den Pfad, auf den der Inhalt verweist. Grundlage ist der Verwendungsindex; Metadaten-Entfernung, WebP und AVIF werden nachgeholt, Inhalte bleiben unverändert. Eine Datei im Datumsordner, die selbst irgendwo verwendet wird, bleibt liegen und wird gemeldet (FILES-01).
- Sicherheitsprüfung: Ein verbliebener Ordner `.elfinder` des entfernten Dateimanagers im Upload-Verzeichnis (auch bei abweichendem `UPLOAD_PATH`) wird als Altbestand gemeldet (FILES-10).
- Neue Testsuite `site-tables` für den Export von Seitentabellen, die Sichtbarkeitsprüfung, den Inhaltsaustausch von Hub-Sites und die Domain-Zuordnung (ACCESS-01, ACCESS-02, AIHUB-02, AIHUB-13).
- Löschfristen für abgelaufene Sitzungen (`sessions`, 1 Tag nach Ablauf), unbenutzte Passwort-Links (`password_resets`, 1 Tag nach Ablauf), Anmeldeversuche und Ratenlimits (`login_attempts`, 2 Tage) sowie abgelaufene E-Mail-Bestätigungen und offene E-Mail-Änderungen im Benutzerkonto (`email_tokens`, 1 Tag nach Ablauf). Die Regeln erscheinen unter *Recht → Löschfristen* und laufen mit dem täglichen Cron und `retention:run`; der Bestätigungsstatus der Adresse bleibt (PRIV-04).
- Der tägliche Cron löscht Datenschutz-Exportdateien der Konto- und Rechnungsauskunft nach 30 Tagen; vorher geschah das erst beim nächsten Export (PRIV-03).
- Beiträge, die ein Bild aus dem Upload-Ordner eines endgültig gelöschten Kontos einbinden, zeigen an seiner Stelle „Bild entfernt“ (PRIV-05).
- Standard-Theme „Meridian“ (`cms-default` 1.2.0): eigene Seiten für die HTML-Sitemap (`/sitemap`: Seiten, Kategorien, Schlagwörter, neueste Beiträge in der Seitensprache) und die Autorenübersicht (`/authors`, `/autoren`) mit Seitentitel und genau einer Hauptüberschrift (THEME-02).
- Standard-Theme: Druckansicht. Kopf, Kategorie-Leiste, Menüs, Sidebar, Newsletter, verwandte Beiträge, Kommentarformular, Fuß, Cookie-Hinweis und „Nach oben“ werden beim Drucken ausgeblendet; Text schwarz auf Weiß, das Ziel externer Links steht in Klammern hinter dem Linktext (THEME-24).
- Standard-Theme: neue Customizer-Farben „Rahmen der Eingabefelder“ (`input_border_color`) und „Kräftige Linien“ (`rule_heavy_color`) unter *Theme → Customizer → Farben* (THEME-08).
- Standard-Theme: `color-scheme: light` und `<meta name="color-scheme" content="light">`; die Farbe der Browserleiste (`theme-color`) folgt dem Seitenhintergrund aus dem Customizer statt eines festen Werts (THEME-29).
- Standard-Theme: Kategorie-, Tag-, Autoren-, Blog- und Startseitenarchive geben eine Meta-Beschreibung (bei Tags die Beschreibung aus der Schlagwort-Verwaltung), `og:locale` und auf der ersten Seite die hreflang-Links `de`/`en`/`x-default` aus (nur wenn hreflang eingeschaltet ist und es die Gegenseite gibt); paginierte Archive erhalten `rel="prev"`/`rel="next"`, solange „Pagination-SEO“ an ist (THEME-25).
- Standard-Theme: neue Helfer `meridian_localized_url()`, `meridian_localized_page_url()`, `meridian_feed_url()` und `meridian_localize_post_rows()` für Themes, die auf `cms-default` aufbauen (CORE-04, THEME-11).
- Titelbilder von Beitrag, Seite und Startseite laden passende Bildgrößen (`srcset`, AVIF/WebP) und nutzen den Alternativtext aus der Mediathek; ohne gepflegten Text bleibt `alt` leer statt den Titel zu wiederholen (THEME-15).
- Autorenkasten unter Beiträgen zeigt den öffentlichen Profiltext und einen Link zum Autorenprofil (THEME-21).
- Kommentare unter einem Beitrag erscheinen seitenweise (50 je Seite, älteste zuerst) mit „← Frühere Kommentare“ / „Weitere Kommentare →“ und „Seite X von Y“; die Überschrift nennt weiter die Gesamtzahl. Ein Beitrag mit 3.000 Kommentaren lädt dadurch rund 64 KB statt 1,7 MB HTML. Verweise auf einen einzelnen Kommentar (`/blog/<slug>?comment=<id>#comment-<id>`, so trägt sie auch der WordPress-Importer ein) zeigen die Kommentarseite, auf der er steht; `CommentService::pageForComment($postId, $commentId)` liefert sie (PERF-07).
- Filter `cms_search_scan_time_limit_ms` und `cms_search_scan_concurrency` für die Seitensuche ohne Suchindex sowie `cms_editorjs_content_styles` für Themes, die Editor.js-Markup selbst ausgeben (PERF-22, PERF-25).
- Filter `cms_kb_linking_version_ttl` (Standard 60 s) und `EntryRepository::invalidateLinkingVersion()` für Plugins, die Knowledgebase-Einträge per eigenem SQL ändern (PERF-04).
- Die Seite *Suchindex → Status* zeigt Indizes aus älteren Versionen als „Neuaufbau nötig“ (PERF-22).
- Admin-Listen „Beiträge“, „Seiten“, „Kommentare“, „Bestellungen“, „Hub-Sites“ und „Tabellen“ haben eine Seitenleiste mit Gesamtzahl („51–100 von 4.900 Beiträgen · Seite 2 von 98“) und wählbarer Seitengröße 50, 100 oder 200 (`?page=`, `?per_page=`). Ältere Einträge sind damit wieder erreichbar (PERF-03, PERF-13).
- `CommentService::countComments()` zählt Kommentare mit denselben Filtern wie die Moderationsliste (PERF-13).
- KI-Kontingent „Provider-Aufrufe pro Nutzer / Tag“ (`daily_provider_calls_per_user`, Standard 1.000) unter *KI-Einstellungen → Quotas*: Jeder echte Aufruf eines KI-Anbieters (Batches, Wiederholungen, Fallback) zählt jetzt auch gegen das Tageskontingent des auslösenden Benutzers (AIHUB-08).
- Rollenmatrix: Die Rechte `use_ai_translation`, `use_ai_rewrite`, `use_ai_summary` und `use_ai_seo_meta` tragen den Hinweis „derzeit nur Admin“; die Gruppe heißt jetzt „KI“ (AIHUB-10).
- Eigenes Editor-Stylesheet `editor-ui.css`: Rahmen, Schnellleiste, Block-Tools, Mediathek-Auswahl und das Panel „Link-Eigenschaften“ werden mit jedem Editor geladen. Der Biografie-Editor im Mitgliederbereich ist dadurch vollständig gestaltet, das Link-Panel liegt dort über dem Text statt am Seitenende (AJS-02).
- Minifizierte Fassungen (`*.min.css`, `*.min.js`) aller eigenen Admin-Stylesheets und -Skripte. Admin und Editor laden sie automatisch, solange sie zur Quelle passen; mit `CMS_DEBUG` oder nach einer Änderung an einer Quelle auf dem Server wird die Quelle ausgeliefert. Die Seite *Diagnose → Assets* nennt bei eigenen Editor-Modulen zusätzlich die Größe der minifizierten Fassung (PERF-15).
- Admin lädt statt der vollständigen Icon-Datei (331 KB) eine Teilmenge `tabler-icons.admin.css` (rund 42 KB) mit den Symbolen, die der Code nennt. Seiten mit Symbolauswahl, Plugin-Seiten und Seitenleisten-Einträge mit anderen Symbolen laden die vollständige Datei; erscheint später ein Symbol ohne Glyphe, lädt `admin-icons.js` sie nach (PERF-15).
- In-App-Dokumentation: Überschriften erhalten Anker wie auf GitHub (Kleinschreibung, Leerzeichen als „-“, Umlaute bleiben, Wiederholungen mit -1, -2 …). Links auf einen Abschnitt eines anderen Dokuments springen damit an die richtige Stelle (REFS-21).
- Sicherheits-Audit: Die Zeile „AntiSpam Runtime aktiv“ bewertet jetzt die integrierten Formulare samt Kontaktformular. Sie prüft die Anbindung an den Formularschutz und die zentrale AntiSpam-Auswertung, zählt die aktiven Formulare und nennt bis zu drei schwach geschützte Formulare (Schutzstufe „niedrig“ = nur Honeypot, oder Rate-Limit 0) mit dem Schutz je Formularzahl (z. B. „Honeypot bei allen, Mindestzeit 3 s bei 2, Rate-Limit bei 1“); die zentrale Auswertung nennt es nur für Formulare ab Stufe standard. Das eingebaute Kontaktformular zählt auch dann, wenn noch niemand `/kontakt` aufgerufen hat; das Audit legt es dabei nicht an (REFS-13).
- Dokumentation: Die Hook-Referenz beschreibt die Aktion `hub_deleted` (seit 4.0.0, Parameter `int $id`), die nach dem endgültigen Löschen einer Hub-Site aus dem Papierkorb ausgelöst wird; seit 4.1.3 entfernt der Core damit die Medienverwendungen der Hub-Site (REFS-01).
- Dokumentation: Die Installationsanleitung beschreibt die Konstanten `CMS_DEBUG_LOG_ALL_QUERIES` (protokolliert im Debug-Modus jede Datenbankabfrage samt Parametern; Hinweis auf Logvolumen und personenbezogene Daten), `DB_COLLATE` (Kollation der temporären Datenbank beim Prüf-Import einer Sicherung) und `SITE_URL_PATH` (Basispfad der Installation für das Routing, Standard `/`), auf Deutsch und Englisch (REFS-17).
- Dokumentation: Das Sicherheits-Audit beschreibt die Prüfpunkte „Reste abgebrochener Updates“ (seit 4.3.5) und „Proxy/CDN vor dem Server“ (REFS-08); die Plugin-Verwaltung hat einen Abschnitt „Bereitstellen“ (Dateiablage unter `CMS/plugins/<slug>/` oder Plugin-Marktplatz, kein ZIP-Upload) (REFS-06).

### Geändert
- Anmeldung: Nach der Anmeldung, beim Aufruf von `/cms-login`, `/cms-register` und `/cms-password-forgot` im angemeldeten Zustand und beim Aufruf von `/admin` oder einer Adminseite ohne Adminrechte leitet das CMS Mitglieder mit einer einzigen Weiterleitung direkt auf die Startseite des Mitgliederbereichs (`/member/dashboard`, bei abgeschaltetem Dashboard `/member/profile`) statt erst über `/member`; nach einer Anmeldung mit `?redirect=/admin` sind es zwei statt drei Sprünge (REFS-19).
- Die Anfrage zum Registrieren eines Passkeys unter *Mitgliederbereich → Sicherheit* gilt fünf Minuten, wie die Anfrage beim Passkey-Login. Wer die Seite länger offen lässt, erhält „Die Passkey-Anfrage ist abgelaufen. Bitte erneut versuchen.“ und lädt die Seite neu (AUTH-05).
- Doku: Das Geräte-Cookie `cms_device` ist als Hilfscookie für verzögerte Sitzungen beschrieben. Es bindet die Sitzung nicht an ein Gerät und schützt nicht vor gestohlenen Sitzungs-Cookies; das hatten Doku und Changelog (2.6.x) bisher behauptet (AUTH-02). Admin-Handbuch, Anmeldeschwellen und Klassenübersicht beschreiben die Passkey-Bestätigung unter `/mfa-challenge` und die Ziele für Mitglieder (AUTH-01, REFS-19).
- *Abos → Rechnungen*: `invoices.view` ist nur noch lesend (Liste, Download, DSGVO-Exporte). Erstellen, Stornieren und erneutes Senden verlangen `invoices.manage`, die Rechnungseinstellungen (Nummernkreis, Absender, Steuermodus) `manage_settings`. Fehlt das Recht, blendet die Seite die Formulare aus und weist Anfragen mit „Keine Berechtigung …“ ab (ACCESS-06).
- Bestellbestätigung des Checkouts: Die Anrede übernimmt aus dem eingegebenen Namen nur Buchstaben, Leerzeichen, Bindestrich und Apostroph (höchstens 60 Zeichen). An dasselbe Postfach gehen höchstens drei Bestätigungen in 24 Stunden; Schreibvarianten derselben Adresse (Groß-/Kleinschreibung, Anführungszeichen, Subadressen wie `name+text@`, bei Gmail auch Punkte) zählen mit; weitere Bestellungen werden trotzdem angenommen, die Erfolgsseite nennt dann die Bestellnummer ohne Bestätigungsmail. Die Kopie an die Admin-Adresse geht immer (ACCESS-07).
- Auf Tabellen mit mehr als 5 000 Zeilen baut der erste Aufruf nach dem Update keine Indizes mehr auf und führt keine Datenübernahmen aus. Das übernimmt das Datenbank-Update (`schema:update --backup` oder *System → Updates*), in Stapeln und ohne PHP-Zeitlimit. Bis dahin meldet die Updates-Seite das Datenbank-Update als ausstehend, und der Prüfer `schema.pending` schlägt Alarm.
- Veröffentlichte Beiträge ohne Veröffentlichungsdatum erhalten ihr Erstelldatum jetzt einmalig und in Stapeln. Das Änderungsdatum bleibt dabei erhalten. Bisher lief dieser Schritt bei jeder Migration über alle Beiträge.
- Die Antispam-Sperrliste und die Monitoring-Trendtabelle werden auch bei Bedarf mit derselben Definition wie im Kernschema angelegt.
- Sitemaps mit mehr als 25.000 Einträgen je Abschnitt werden in nummerierte Teile geschrieben (`posts-1.xml`, `posts-2.xml` …, ebenso Bilder, englische Inhalte und Plugin-Seiten); der Index `sitemap.xml` nennt genau die geschriebenen Dateien. Passt ein Abschnitt in eine Datei, bleibt der bisherige Name. Unter dem bisherigen Namen eines geteilten Abschnitts (`/posts.xml`) liefert das CMS einen Index der Teile statt einer leeren Liste (PERF-01).
- Liefert das CMS eine Sitemap selbst aus, sendet es einheitliche Cache-Header (eine Stunde, `Expires` und `Surrogate-Control` passend, kein `Pragma`) sowie `ETag` und `Last-Modified` und beantwortet bedingte Anfragen mit 304 (PERF-12).
- Die englische Startseite steht in `en-pages.xml` als `/en`, passend zu ihrem Canonical (CORE-12).
- Darf PHP den Web-Root nicht beschreiben, speichert das CMS das Sitemap-Bundle unter `cache/sitemap-bundle/`, statt die Sitemap bei jedem Abruf neu zu erzeugen (PERF-01).
- Die Beitragsliste blättert mit `?page=N`. Ältere Links mit `?p=N` funktionieren weiter, ihr Canonical zeigt auf `?page=N`. In der englischen Liste bleiben die Seitenlinks unter `/en/blog` (CORE-01).
- Blog, Kategorie-, Schlagwort- und Autorenarchiv, Startseite und Feed sortieren einheitlich: neueste zuerst, bei gleichem Veröffentlichungszeitpunkt nach Beitrags-ID. Beim Blättern erscheint kein Beitrag mehr doppelt, und keiner fehlt. Ein veröffentlichter Beitrag ohne Veröffentlichungsdatum wird nach seinem Erstellungszeitpunkt einsortiert, statt am Ende der Liste zu landen oder auf der Startseite zu fehlen (CORE-07).
- Hinter der letzten Seite liefern Blog und Autorenarchiv jetzt 404, statt die letzte Seite unter einer erfundenen Seitennummer zu zeigen. Kategorie- und Schlagwortarchiv taten das schon (CORE-07).
- Hintere Blogseiten laden schneller: Erst werden nur die IDs der Seite aus dem Index bestimmt, danach werden ganze Beiträge geladen. Die Gesamtzahl kommt aus dem Cache. Auf MySQL 8.0 nennt die Abfrage den passenden Index ausdrücklich (25.000 Beiträge, letzte Seite: 17 statt 77 ms) (PERF-20).
- Das Autorenarchiv nutzt einen Index je Sprache für Autor, Status, Sprache und Datum. Es sortiert nicht mehr alle Beiträge des Autors, und auch hintere Seiten und die Gesamtzahl kommen ganz aus dem Index (54.000 Beiträge eines Autors, letzte Seite auf MariaDB: 17 statt 814 ms). Ob es den Autor gibt, prüft es mit einer einzelnen Zeile statt mit einer Zählung (PERF-21).
- Schlagwort-Übersicht und Schlagwortwolke werden in der Datenbank gezählt. Die Wolke lädt nur die angezeigten 20 Einträge. Haben an der Grenze sehr viele Schlagwörter dieselbe Zahl (etwa Tausende einmal verwendete aus einem Import), lädt sie davon höchstens 200. Der Neuaufbau braucht kaum mehr Speicher als ein Aufruf aus dem Cache: vorher etwa 10 MB mehr bei 5.000 Beiträgen, jetzt unter 0,1 MB (PERF-19).
- Die Gesamtzahlen von Blog, Schlagwort- und Autorenarchiv liegen je Liste in einem eigenen kleinen Cache-Eintrag. Vorher lagen alle in einem Eintrag, der mit jeder besuchten Schlagwort- oder Autorenseite wuchs und bei jedem Aufruf von Startseite, Blog und Feed ganz gelesen wurde (AP-436-04).
- Das Kategoriearchiv geht auch ohne Suchbegriff immer von den Beiträgen der Kategorie aus. MySQL 8.0 wählte sonst einen ungünstigen Einstieg über alle Beiträge (PERF-05).
- Tag-Archiv und Tag-Feed sortieren über den Sortierschlüssel der Zuordnungstabelle, ohne temporäre Tabelle und ohne Nachsortieren aller Beiträge des Schlagworts. Beim Speichern eines Beitrags wird der Schlüssel aktualisiert. Fehlende Schlüssel, etwa nach einem Import oder nach dem Zusammenführen von Schlagwörtern, trägt der tägliche Cron-Lauf nach. Bis dahin bleibt die Reihenfolge richtig, nur langsamer (PERF-18).
- Private Seiten und die Vorschau von Seitenentwürfen funktionieren jetzt bei jeder Permalink-Struktur, auch bei der Standard-Struktur `/blog/%postname%`: Angemeldete sehen private Seiten, Anonyme werden zum Login geleitet; Entwürfe sehen Autor, Administratoren und Redakteure mit `manage_pages` als Vorschau mit `noindex`, alle anderen erhalten 404 (CORE-02).
- Unter `/en/<slug>` und `/en/blog/<slug>` erscheint die Seite bzw. der Beitrag, deren EN-Slug passt, auch wenn ein anderer Inhalt denselben Text als deutschen Slug hat. Beim Speichern darf ein Slug nicht mehr mit dem EN-Slug einer anderen Seite bzw. eines anderen Beitrags übereinstimmen; das Speichern meldet dann „Dieser Slug ist bereits vergeben.“ (CORE-08).
- Unter einer Hub-Domain leiten Login, Registrierung, Passwort vergessen, MFA, `/admin`, `/member` und `/dashboard` dauerhaft (301, bei Formularen 308) auf dieselbe Adresse der Hauptdomain weiter. Sitzung und Anmeldung bestehen damit nur noch auf der Hauptdomain; alle übrigen Adressen der Hub-Domain bleiben unverändert (AIHUB-12).
- Der Aufrufzähler der Beiträge schreibt nicht mehr bei jedem Aufruf in die Datenbank, sondern sammelt die Aufrufe und schreibt sie höchstens einmal je Minute in einer Anweisung. Die Zahl im Admin kann dadurch kurz nachlaufen (PERF-06).
- Öffentliche Antworten senden kein `Pragma: no-cache` mehr neben `Cache-Control: public`; Admin, Mitgliederbereich und private Antworten behalten es (PERF-11).
- Der Zwischenspeicher liefert gespeicherte Werte mit und ohne APCu in derselben Form (Objekte als Arrays, `1.0` bleibt Kommazahl). Eine Speicherdauer von 0 oder weniger löscht den Eintrag (CORE-15).
- Sicherungen enthalten nur noch Tabellen mit dem Präfix dieser Installation (`DB_PREFIX`). Tabellen anderer Anwendungen oder einer zweiten Installation in derselben Datenbank gelangen nicht mehr in Dumps und Offsite-Kopien (INJECT-01).
- Die Wiederherstellung führt nur Anweisungen für eigene Tabellen aus. Ältere Sicherungen mit fremden Tabellen bleiben einspielbar: Anweisungen auf fremde Tabellen werden übersprungen und gemeldet, in der Admin-Meldung, im Protokoll und im Trockenlauf von „Prüfen“ als Warnung. Ausgeführt werden dabei nur die Anweisungsformen, die Sicherungen des CMS und übliche `mysqldump`-Dumps schreiben. Jede betroffene Tabelle zählt, auch hinter `JOIN`, in Mehrtabellenformen von `UPDATE`/`DELETE` und bei `ALTER TABLE … RENAME TO`. `USE`, `CREATE`/`DROP DATABASE`, Trigger, Routinen und `LOAD DATA` aus Dumps anderer Werkzeuge werden übersprungen und mit Namen gemeldet (INJECT-01).
- Liegt `uploads/`, `themes/` oder `plugins/` über einen symbolischen Link auf einem anderen Speicher, bleibt der Link bei einer Wiederherstellung erhalten; getauscht wird der Inhalt im Linkziel. Ein Link ohne gültiges, beschreibbares Ziel oder ohne Platz für das 1,1-Fache des entpackten Inhalts bricht die Wiederherstellung vor Snapshot und Datenbank ab. Reste einer früher gescheiterten Wiederherstellung im Linkziel bleiben dabei unangetastet (FILES-02).
- Jede Datenbankverbindung nimmt `NO_BACKSLASH_ESCAPES` aus dem `sql_mode` der Sitzung; alle übrigen Modi des Servers bleiben (INJECT-04).
- Core-Update entfernt oder ersetzt im CMS-Verzeichnis nur noch Einträge, die zum Core gehören. Eigene Dateien und Ordner wie `.well-known/`, `.user.ini`, `robots.txt`, `favicon.ico`, Verifizierungsdateien von Suchmaschinen oder `sitemap.xml` bleiben bei einem Update erhalten (UPD-01).
- Eine angepasste `.htaccess` wird beim Core-Update durch die neue ersetzt und die alte als `.htaccess.bak-<Version>` im CMS-Verzeichnis aufbewahrt (gleicher Inhalt: keine weitere Sicherung; scheitert das Update, wird die Sicherung wieder entfernt) (UPD-01).
- Installer bei bestehender Installation: Zugang über das Web nur noch mit erfüllter MFA-Pflicht (wie `/admin` und `update.php`) und dem Recht `manage_settings` (UPD-02).
- Die angezeigten Cron-Befehle (Admin → Cron-Status, Mail-Einstellungen) laufen mit `sudo -u <Webserver-Benutzer>` (UPD-04).
- Update-Prüfung im Admin akzeptiert nur Versionsangaben der Form `x.y.z` aus dem Marketplace-Feed und dem GitHub-Tag; andere Angaben werden protokolliert und als „kein Update verfügbar“ behandelt, `update:check` meldet sie mit `update_version_invalid` (UPD-07).
- `build-release.php` prüft beim Bau, dass `core/core-root-entries.json` genau die oberste Ebene des Update-Pakets nennt (UPD-01).
- Neuschreiben von `config/app.php` (Installer bei Update und Neuinstallation, Einstellungsseite mit Ersatzvorlage): Nach dem Übernehmen eigener Konstanten prüft das CMS gegen, ob jede Konstante der bisherigen Datei in der neuen definiert ist (per `define()` oder `const`). Fehlt eine, bricht es mit „Konstante(n) … würden beim Neuschreiben verloren gehen“ ab und lässt die Datei unverändert (UPD-03).
- Bilder, die Mitglieder in einem Editor-Profilfeld hochladen oder per Adresse einfügen, zählen jetzt zum Upload-Kontingent (`CMS_MEMBER_UPLOAD_QUOTA_MB`). Belegt sind die Mitglieder-Dateien und die Editor.js-Bilder zusammen, auch beim Upload über `/api/upload`. Über der Grenze lehnt der Editor den Upload mit einer Meldung ab (FILES-05).
- Die erzeugte `uploads/.htaccess` wird nur noch geschrieben, wenn sich ihr Inhalt ändert (beim Speichern der Medien- oder Browser-Cache-Einstellungen bzw. einmal, wenn sie noch aus einer älteren Fassung stammt), nicht mehr bei jedem Seitenaufruf, der die Mediathek lädt (FILES-04).
- Mit ausgeschaltetem „Uploads-Verzeichnis schützen“ bleibt `uploads/.htaccess` mit der Sperre für Skripte und versteckte Dateien bestehen; entfernt werden nur die Kopf- und Cache-Regeln. Bisher wurde die Datei gelöscht (FILES-03).
- *Performance → Medien-Optimierung* und die Speicherplatz-Kennzahl überspringen alle versteckten Ordner und Dateien im Upload-Verzeichnis (bisher nur die elFinder-Vorschaubilder), auch bei abweichend gesetztem `UPLOAD_PATH` (FILES-10).
- Mitgliedernachrichten: Neue Nachrichten gehen nur noch an den Benutzernamen eines Kontos. E-Mail-Adresse, Anzeigename und Konto-ID werden nicht mehr als Empfänger aufgelöst. Konten mit privatem Profil nehmen neue Nachrichten erst nach vorherigem Kontakt an. Die Rückmeldung lautet immer „Nachricht wurde gesendet, sofern es das Konto gibt und es Nachrichten von dir annimmt.“ Antworten gehen an den Gesprächspartner des Threads (ACCESS-03).
- Seitentabellen: Der CSV-Export ist für neue Tabellen und für Tabellen ohne gespeicherten Schalter standardmäßig aus. Auch aus TablePress übernommene Tabellen haben ihn jetzt ausgeschaltet; bisher schaltete der WordPress-Importer ihn für jede Tabelle ein (ACCESS-02).
- Hub-Sites: Die Zuordnung Domain → Hub-Site wird als Option gespeichert. Anfragen mit fremdem Host (Bots, Scanner) fragen die Hub-Sites nicht mehr ab, eine Hub-Seite lädt nur noch ihre eigene Zeile (AIHUB-13).
- Endgültiges Löschen eines Kontos unter *Benutzer* behandelt die Daten der Person wie ein ausgeführter Löschantrag: Formulareingänge, Newsletter-Abonnement, Feed-Abo und -Digest, Community-Daten und der Sperrvermerk der Rechnungen. Daten ohne Kontobezug werden nur über eine bestätigte E-Mail-Adresse zugeordnet (PRIV-02).
- Beim endgültigen Löschen eines Kontos (Benutzerverwaltung oder Löschantrag) werden zusätzlich gelöscht: die Upload-Ordner `uploads/member/user-<id>/` und `uploads/editorjs/user-<id>/` samt Medieneinträgen (unumkehrbar), kontobezogene Theme-Anpassungen, offene Passwort-Links und Anmeldeversuche der Adresse bzw. des Benutzernamens sowie alle Datenschutz-Exportdateien der Person. Anmeldeversuche und Sperren werden auch unter den kontobezogenen Schlüsseln (Konto-ID, MFA, Anmeldename, gekürzte lange Kennungen) gelöscht. Seitenaufrufe, Core Web Vitals und die Funktionsnutzung bleiben für die Statistik, verlieren aber den Kontobezug (PRIV-02, PRIV-03, PRIV-05).
- Der Datenschutz-Link von Kontaktformular, Newsletter-Anmeldung, Cookie-Banner, Cookie-Einstellungsseite und Registrierung zeigt auf die unter *Recht → Rechtstexte* zugeordnete, veröffentlichte Datenschutzerklärung. Ohne veröffentlichte Seite steht der Text ohne Link. Eine eingetragene Adresse gilt weiter, wenn sie extern ist oder auf eine veröffentlichte Seite zeigt. Die Zuordnung der Datenschutzerklärung setzt jetzt auch den Datenschutz-Link der Formulare. Ein leeres Feld *Datenschutz-Link* (Formulare) bzw. *Datenschutz-URL* (Cookie-Manager) bedeutet die zugeordnete Datenschutzerklärung; der Cookie-Manager speichert dafür nicht mehr `/datenschutz` (REFS-18).
- Bezeichnungen und Beschreibungen der eingebauten Löschregeln (Core, Mail, Webhooks, Rechnungen, Community) sind übersetzt; die englische Oberfläche zeigt sie auf Englisch (REFS-09).
- Standard-Theme: Untermenüs im Header melden ihren Zustand an Screenreader (`aria-haspopup`, `aria-expanded`); Escape schließt ein offenes Untermenü und setzt den Fokus auf den Menüpunkt (THEME-23).
- Standard-Theme: `theme.js` enthält keinen Code mehr für Markup, das das Theme nicht ausgibt (alte Dropdown-Klassen, `#site-header`, Teilen-Knopf, eigener Cookie-Banner, `data-src`-Nachladen, Lesefortschritt); auch die Stilregel für den Lesefortschritt (`#readingProgress`) ist aus `style.css` entfernt (THEME-23).
- Standard-Theme: Die Brotkrumen über Beiträgen brechen auf schmalen Bildschirmen in eine zweite Zeile um, statt alle Glieder zu stauchen (THEME-13).
- Standard-Theme: Das Badge „UPDATE“ ist größer (0,7 rem) und dunkler und erreicht 4,5:1 Kontrast (vorher 4,26:1) (THEME-14).
- Standard-Theme unter `/en`: Startseite (auch im Modus „Landing Page“ mit Beitragsliste), Blog, Kategorie-, Tag- und Autorenarchive, „Neueste Beiträge“, „Verwandte Beiträge“ und die Rückfallvorlage (z. B. `/en/authors`, `/en/sitemap`) zeigen nur noch Beiträge mit englischer Fassung, mit englischem Titel, Auszug und Link. „Verwandte Beiträge“ berücksichtigen auch Zusatzkategorien; Kategorielinks in Seitenleiste und Footer führen zur englischen Archivadresse. Deutsche Seiten zeigen weiterhin alle Beiträge (CORE-04).
- Standard-Theme unter `/en`: Logo, Brotkrumen, Suche, Blog-Links, Fußlinks und die Schaltflächen der Fehlerseite bleiben in der englischen Fassung (`/en/…`). Impressum, Datenschutz und „Über uns“ werden in der englischen Fassung verlinkt, sonst die deutsche Seite (CORE-04, THEME-11).
- Standardmenüs neuer Installationen: Einträge folgen der Seitensprache (Ziel mit `/en`, Text aus dem Sprachkatalog); optionale Seiten (Über uns, Impressum, Datenschutz) erscheinen nur, wenn sie veröffentlicht sind. Im Menü-Editor gespeicherte Menüs bleiben unverändert (THEME-11).
- Mobiles Standardmenü ohne Eintrag „Anmelden“: Der Kopf zeigt Anmelden/Registrieren bzw. Mein Bereich/Abmelden selbst; ein gespeicherter Anmelde- oder Registrieren-Eintrag erscheint nicht mehr doppelt und angemeldet nicht mehr (REFS-20). Neue Installationen erhalten kein allgemeines Menü „footer“ mehr; die Footer-Spalte „Rubriken“ zeigt ohne eigenes Menü die Kategorien (THEME-11).
- Standard-Theme: Footer-Beschreibung und Spaltentitel (solange die Vorgabe unverändert ist), „Blog“, „Abmelden“, die Kennzeichnung „Tag: …“ und der Dokumenttitel „Blog“ erscheinen in der Seitensprache (THEME-10, THEME-11, THEME-22, THEME-25).
- Cookie-Banner des Standard-Themes (ohne Rechtsmodul): Texte in der Seitensprache; der Banner steht mit `hidden` im HTML und erscheint erst per Skript, wenn noch keine Wahl gespeichert ist (THEME-12).
- Anmelde-, Registrierungs- und Passwort-vergessen-Seite des Standard-Themes (Modus „legacy“) und ihre Fehlermeldungen in der Seitensprache; die Schaltfläche „Passwort anzeigen“ übernimmt ihre Beschriftung aus der Seite (THEME-27).
- Das Newsletter-Widget des Standard-Themes führt auf die Anmeldeseite des Newsletters (`/newsletter`, englisch `/en/newsletter`) statt in die Konto-Registrierung (THEME-20).
- Theme-Customizer prüft Eingaben je Feldtyp (Farben als Hex-Wert, Zahlen mit Mindest- und Höchstwert, Auswahl nur aus den Optionen, Links nur `http(s)`, `mailto:`, `tel:`, Pfad oder Anker, Buchstabenabstand als CSS-Länge). Ungültige oder nicht gespeicherte Felder werden gemeldet, der alte Wert bleibt (THEME-17).
- Footer und Standardmenüs prüfen optionale Seiten (Impressum, Datenschutz, Über uns) mit einer zwischengespeicherten Abfrage: drei Datenbankabfragen weniger je Seitenaufruf (PERF-10).
- Kleinere Verbesserungen im Standard-Theme: Kategoriename statt Kürzel im Startseiten-Badge, keine „Slug“-Zeile mehr auf Seiten, Lesezeit und Initialen mit Umlauten korrekt, jedes `<time>` mit `datetime` im ISO-Format (auch „vor 3 Tagen“ in der Blog-Seitenleiste), Listentitel als Überschriften, Beschriftungen für Screenreader in der Seitensprache (THEME-28).
- `cms-default` trägt die Version 1.2.0 und setzt 365CMS 4.3.6 voraus (THEME-26).
- Die Seitensuche `/search` grenzt Seiten und Beiträge über den Suchindex ein und liest nur noch passende Zeilen statt der ganzen Tabelle: Eine Suche ohne Treffer auf 5.000 Beiträgen braucht rund 3–5 statt 105–180 ms Datenbankzeit. Treffer und Reihenfolge bleiben gleich, auch bei Akzenten (`cafe`/`Café`, `senor`/`Señor`) und langen Auszügen, die der Index jetzt vollständig enthält (PERF-22).
- Ohne Suchindex sucht die Seitensuche wie bisher in den Tabellen, jetzt mit Zeitlimit je Abfrage (1,5 s) und höchstens zwei gleichzeitigen Durchläufen, damit viele Suchanfragen die Datenbank nicht blockieren (PERF-22).
- Die Glossar-Verlinkung der Knowledgebase hält ihre Einträge im Cache und prüft je Seite nur Begriffe, die im Text vorkommen: 1.000 Einträge machen eine Beitragsseite kaum langsamer. Den Stand der Einträge bestimmt eine Abfrage höchstens einmal je Minute statt bei jedem Seitenaufruf; die Anzahl aller Einträge wird nur noch bei aktivem Ausgabepuffer gezählt. Änderungen über Admin und Import wirken weiter sofort, Änderungen direkt in der Datenbank nach höchstens 60 Sekunden (PERF-04).
- Sprachkataloge werden nur noch für die Sprache geladen, die eine Anfrage nutzt, und als PHP-Datei unter `cache/lang/` (Rechte 0644) vorgehalten, die OPcache im Speicher hält. Kann ein anderer Benutzer (Cron, Konsole) die Datei nicht lesen, gilt ohne Warnung der bisherige Weg (PERF-24).
- Newsletter, Downloads und Papierkorb melden ihre Löschfristen erst an, wenn die Löschfristen gelesen oder ausgeführt werden, nicht mehr bei jedem Seitenaufruf (PERF-24).
- `time_ago()` kommt ohne die Bibliothek Carbon aus; Beitragslisten laden Carbon nicht mehr. Die Ausgabe bleibt gleich (PERF-16).
- Die CSP-Laufzeit, die jede Seite inline enthält, ist ohne Kommentare und Einrückung rund 4,5 statt 7,8 KB groß; enthält sie mehrzeilige Zeichenketten, bleibt sie ungekürzt (PERF-14).
- `editorjs-content.css` wird nur auf Seiten mit Editor.js-Inhalt geladen, nicht mehr auf Startseite, Blogliste, Archiven, Suche oder Sitemap. Beitrag, Seite, Knowledgebase-Eintrag und Autorenprofil laden Datei und kritische Regeln im `<head>`; wird Inhalt erst später gerendert, kommen beide am Seitenende (PERF-25).
- Nur noch ein Bild je Beitrag oder Seite lädt mit hohem Vorrang: Hat ein Beitrag ein Beitragsbild oder eine Seite ein Seitenbild, laden die Bilder im Inhalt verzögert (PERF-23).
- PhotoSwipe lädt Bibliothek und Stylesheet mit der Dateiversion; ein Update der Bibliothek erreicht Browser sofort (PERF-26).
- Beiträge, Seiten, Kommentare, Bestellungen, Hub-Sites und Tabellen werden im Admin auf dem Server seitenweise geladen statt fest die neuesten bzw. zuletzt geänderten 200 Einträge zu lesen. Sortiert wird nach Datum und bei gleichem Zeitpunkt nach ID, damit Seitengrenzen stabil bleiben. Die Sortierung per Spaltenkopf ordnet nur die angezeigte Seite (PERF-03, PERF-13).
- Kommentarliste: Die Zeilenaktionen teilen sich ein Formular, und die Symbole kommen aus einem SVG-Sprite der Seite. Die Seite ist damit rund 230 KB statt 2,5 MB groß (PERF-13).
- Beitrags- und Seitenliste: Die Statuskacheln zählen in einer Abfrage statt in sieben bzw. fünf. Die Zeilenaktionen nutzen ein gemeinsames Formular, die Seitenliste lädt den englischen Inhalt nicht mehr mit. Ein Wechsel von Filter oder Suche behält die gewählte Seitengröße (PERF-03).
- Bestellungen: Das Aktionssymbol je Zeile kommt aus einem SVG-Sprite, „Paket zuweisen“ trägt nur noch Benutzer und Paket statt der ganzen Bestellung samt Kontaktdaten im HTML. Die Seite ist bei 1.000 Bestellungen deutlich kleiner als die bisherigen rund 1,1 MB (PERF-13).
- Der Kategoriefilter der Admin-Beitragsliste liest erst die Beiträge der Kategorie und dann deren Zeilen, statt „Hauptkategorie oder Zusatzkategorie“ für jeden Beitrag zu prüfen (PERF-09).
- Admin-Dashboard: Benutzer, Seiten, Beiträge, Sitzungen und Bestellungen werden je in einer Abfrage gezählt, ohne Spaltenprüfung über `information_schema` (34 statt 59 Abfragen je Aufruf). Bestellstatus mit Großbuchstaben oder Leerzeichen werden einmalig normalisiert (PERF-08).
- Mitglieder-Übersicht: Newsletter-Status, ungelesene Benachrichtigungen, Inhaltszahlen, Plugin-Widget-Einstellungen und Web-Vitals-Einstellungen brauchen je eine Abfrage (35 statt 47 Abfragen je Aufruf) (PERF-08).
- Die Ergebnisse von `Database::tableExists()` und `columnExists()` merkt sich ein Web-Request zusätzlich in `cache/db_runtime_exists_*.flag` (vorhandene Tabellen und Spalten eine Stunde, fehlende fünf Minuten). Seitenaufrufe fragen dadurch im Dauerbetrieb nicht mehr `information_schema` ab. Die Datenbankverbindung meldet Schemaänderungen auch über `getPdo()->exec()`, damit neu angelegte oder gelöschte Tabellen und Spalten sofort sichtbar sind. Schemaänderungen und `Database::flushSchemaCache()` auf der Konsole und im Cron bereinigen dieselbe Datei; Wiederherstellung (`backup:restore`) und Neuinstallation verwerfen sie (PERF-08).
- Die Karte „Ausstehende Prüfungen“ und die Badges „Beiträge“/„Seiten“ lesen die wartenden Inhalte einmal je Request (PERF-08).
- Plugin cms-importer: Die eigenen Tabellen (`import_log`, `import_meta`, `import_items`) werden nur noch angelegt bzw. ergänzt, wenn sich ihr Schemastand geändert hat (Option `cms_importer_db_version`), nicht mehr in jeder Anfrage. Normale Seitenaufrufe sparen damit drei `CREATE TABLE` und drei `SHOW COLUMNS` (AIHUB-03).
- Plugin cms-importer: Ein Importschritt nimmt zuerst die Sperre des Imports und liest die Importdatei erst danach. Ein zweiter Klick oder Tab antwortet sofort mit „läuft bereits“, ohne die Datei zu lesen. Folgeschritte lesen die Einträge aus einem Zwischenspeicher statt die bis zu 50 MB große Datei jedes Mal neu zu parsen (AIHUB-07).
- Plugin cms-importer: Der Dialog von „Nur importierte Tabellen löschen“ nennt die Zahl der betroffenen Tabellen und der Tabellen, die stehen bleiben (AIHUB-01).
- Newsletter-Import: Mit Kopfzeile werden die Spalten über ihren Namen zugeordnet (email, first_name, last_name, status, segment, language; auch E-Mail, Vorname, Nachname, Thema, Sprache), Reihenfolge beliebig, unbekannte Spalten werden ignoriert. Ohne Kopfzeile gilt weiter E-Mail;Vorname;Nachname;Thema. Thema und Sprache werden je Zeile übernommen (CSV-01).
- Captcha: Bei Proof-of-Work und Bild-Captcha nimmt die Prüfung die barrierefreie Rechenaufgabe je IP-Adresse höchstens dreimal in der Stunde an, danach nur noch das eigentliche Verfahren. Das Verfahren „Rechenaufgabe“ selbst bleibt unbegrenzt. Doku und Hinweis bei der Registrierungs-Option sagen offen, dass das Captcha gezielte Skripte nur bremst (RACE-05).
- E-Mail-Änderung: An dieselbe Zieladresse gehen höchstens 3 Mails je Stunde, gezählt über alle Konten. Darüber wird die Änderung ohne neue Mail gespeichert, und das Profil meldet, dass bereits ein Link versendet wurde; der zuletzt versendete Link an dieselbe ausstehende Adresse bleibt gültig (RACE-04).
- KI-Übersetzung: Kurze Textsegmente (z. B. Tabellenzellen) werden zu größeren Stapeln gebündelt (bis 40 Segmente, weiterhin höchstens 2.400 Zeichen je Aufruf). Eine Übersetzung löst höchstens das Dreifache der geplanten Stapel und höchstens 40 Anbieter-Aufrufe je Anfrage aus, einschließlich Wiederholungen und Fallback. Unverändert zurückgegebene Segmente werden einmal je Stapel gemeinsam nachgefragt statt einzeln. Braucht eine Übersetzung schon im Plan mehr als 40 Aufrufe, lehnt das CMS sie vor dem ersten Aufruf ab. Die geplanten Aufrufe werden vor dem Start gegen die Kontingente reserviert (AIHUB-08).
- KI-Anbieter: Wird der Endpunkt eines Anbieters auf einen anderen Host (Schema, Host oder Port) umgestellt, verwirft das CMS den gespeicherten API-Key, sofern beim Speichern kein neuer eingegeben wird, und weist darauf hin. Ein alter Typ-Schlüssel (z. B. `openai_api_key`) gilt nur noch für die Anbieter, die ihn schon vorher mit demselben Host nutzten; neu angelegte Anbieter erben ihn nicht und brauchen einen eigenen Schlüssel (AIHUB-09).
- Doku: KI-Rechte für Redakteure sind in RBAC und KI-Doku als „derzeit nur Admin“ beschrieben; die Freigabe für weitere Rollen ist für 4.4 vorgesehen (AIHUB-10).
- Link-Panel: `example.com:8080/x` und `localhost:3000` erhalten das Schema `https`, eine reine E-Mail-Adresse `mailto:`. Adressen mit Leerzeichen und bloße Wörter ohne Punkt oder Schrägstrich (z. B. `seite`) gelten als ungültig; „Übernehmen“ bleibt dann gesperrt. Abfragen wie `?seite=2` sind erlaubt (AJS-08).
- Editor-Skripte schreiben Status-Meldungen nur noch mit `CMS_DEBUG` in die Browser-Konsole; Warnungen und Fehler erscheinen weiterhin (AJS-10).
- Zeilen der Linkbeziehung im Link-Panel sind mindestens 24 px hoch und damit leichter zu treffen (WCAG 2.2, 2.5.8) (AJS-11).
- Die Hinweise „Anzeige kennzeichnen?“ in der Checkliste erkennen auch `<a rel="sponsored">` im HTML-Block, bleiben nach dem Laden des Editors stehen und folgen Eingaben dort sofort (AJS-03).
- Der Editor.js-Sanitizer (`EditorJsHtmlSanitizer`) parst Inline-HTML und HTML-Blöcke jetzt mit dem HTML5-Parser von PHP statt mit der alten libxml-API. Das Ergebnis hängt nicht mehr von der libxml-Version des Servers ab, und ein zweiter Bereinigungsdurchlauf ändert ein bereinigtes Ergebnis nicht mehr. Sichtbare Unterschiede in neu gespeicherten Inhalten: geschützte Leerzeichen erscheinen als `&nbsp;`, Tabellen erhalten ein `<tbody>`, und ein führender Zeilenumbruch in `<pre>` bleibt erhalten. HTML, das tiefer als 512 Ebenen verschachtelt ist, wird vor dem Bereinigen ohne Parser flach neu geschrieben: Elemente unterhalb von Ebene 256 entfallen, ihr Text bleibt (XSS-01).
- Die gebündelten Dompdf-Pakete (`dompdf`, `dompdf-php-font-lib`, `dompdf-php-svg-lib`, `masterminds-html5`, `sabberworm-php-css-parser`) werden ohne Entwicklerdateien ausgeliefert: kein `bin/`, kein `phpunit.xml`, keine Paket-Doku (README, CHANGELOG, RELEASE, UPGRADING) und kein `composer.json`. Lizenz-, Autoren- und VERSION-Dateien bleiben (DEPS-04).
- Die Asset-Doku nennt als Quelle der Bibliotheken die Registry (npm/Packagist mit Version) und beschreibt `CMS_ASSETS/` als privates Repository der Maintainer. Für den lokal gebauten Editor.js-Link-Build (`editorjs/link.umd.js`) ist die SHA-256 der ausgelieferten Datei dokumentiert und wird automatisch geprüft (DEPS-03). Build-Skript und Lockdatei unter `.github/deps/` sind dort als früher vorhanden beschrieben; die Stände stehen in der Spalte *Runtime-Stand* (REFS-23).
- Hooks: `doAction()`, `doActionIsolated()` und `applyFilters()` sortieren die Prioritäten nur noch, wenn eine neue Priorität hinzukommt, nicht mehr bei jedem Aufruf. Registriert ein Callback während eines Laufs weitere Callbacks mit höherer Priorität für denselben Hook, laufen diese jetzt noch im selben Lauf. Callbacks mit gleicher oder niedrigerer Priorität laufen wie bisher erst beim nächsten Auslösen. Ein Callback einer späteren Priorität, der während des Laufs entfernt wird, läuft nicht mehr. Ein Hook-Aufruf ist dabei etwa so schnell wie in 4.3.5 (CORE-14).
- Einstellungen → Lokalisierung: Das Feld heißt jetzt „Zeitzone für Redaktionskalender und Community“ und hat einen Hilfetext. Die Option wirkt wie bisher nur dort. Veröffentlichungsplanung, Editor, Theme, Feeds und Datenbanksitzung rechnen weiter in der Serverzeitzone aus `config/app.php`. Die Zeitzone soll in 4.4 für die ganze Website gelten (CORE-09).
- Community-Verwaltung → Meldungen: Die Auswahl „Ergebnis“ beim Erledigen nutzt jetzt die Meldestatus-Texte (`community.report.status.*`) statt doppelt gepflegter eigener Texte. Die Texte für „Berechtigt (Maßnahme ergriffen)“ und „Unbegründet“ bleiben gleich (REFS-15).
- Dokumentation: Die englische Zusammenfassung der Hook-Referenz ist auf Stand 4.3.x und nennt die Filter `cms_post_sponsorship`, `cms_sponsored_badge_html` und `cms_link_rel_policy` aus 4.3.5 sowie die übrigen in 4.3.x neuen oder geänderten Hooks (REFS-02).
- Dokumentation: Die Entwicklerliste schreibt für Changelog-Einträge das Format vor, das dieser Changelog tatsächlich verwendet: `## [X.Y.Z] - YYYY-MM-DD` mit den Unterabschnitten Hinzugefügt, Geändert, Veraltet, Entfernt, Behoben und Sicherheit (REFS-04).
- Dokumentation: Abschnitt 31 der Entwicklerliste und die Statusseite führen Konsole (`cli.php`) und Alarme als seit 4.3.0 ausgeliefert, ergänzen den Stand 4.3.1 bis 4.3.5 und beschreiben den lokalen Testlauf mit `run-all.php`; eine CI wird nicht mehr behauptet (REFS-05).

### Veraltet
- `cron.php` als root: In 4.3.6 gibt es dafür nur Warnung und Alarm `cron.as_root`. Ab 4.4 wird ein solcher Lauf abgewiesen; wer ihn bewusst braucht, setzt dann `define('CMS_CRON_ALLOW_ROOT', true);` in `config/app.php` (UPD-04).

### Entfernt
- Sonderwege für nicht ausgelieferte Plugins und Themes: die CSRF-Ausnahme des M365-Lizenz-Plugins, die festen Adminseiten der M365-Plugins (Azure, Landing, Matrizen), der nie ausgelöste Filter `phinit_head_meta_data`, die PHINIT-Datumsfunktionen der Wissensdatenbank, die Customizer-Aktion `phinit_customizer` im Theme-Editor und die feste CSRF-Ausnahme für die Favoriten des PHINIT-Themes bis 1.7.34 (`phinit_toggle_favorite`, Token-Aktion `phinit_favorite_<typ>_<id>`). Betroffene Plugins melden ihre Routen und Seiten über die neuen Filter an (REFS-24).
- Der ungebremste Migrationsschritt aus Schema v12, der bei jeder Migration das Veröffentlichungsdatum aller Beiträge nachzog. Den Schritt übernimmt jetzt die Übernahme `schema_v29_published_at`.
- Die Ausnahme, über die alte elFinder-Vorschaubilder unter `uploads/.elfinder/.tmb/` trotz versteckter Pfadsegmente ausgeliefert wurden (FILES-10).
- `MessageService::getMessage()` ohne Aufrufer im Core. Ersatz: `getThread()` (markiert gelesen) bzw. `markThreadRead()` (ACCESS-04).
- Die Regeln der Editor-Oberfläche stehen nicht mehr in `admin.css` (jetzt in `editor-ui.css`) (AJS-02).
- `CMS/assets/masterminds-html5/bin/entities.php`: ein Generator-Skript ohne Zugriffssperre im Webroot, das bei direktem Aufruf eine Datei von w3.org lud. Dazu `CMS/assets/dompdf/phpunit.xml` und die Paket-Doku der Dompdf-Pakete (DEPS-04).
- Nie geladener Code: die Klasse `SupportModule` mit der Ansicht `admin/views/system/support.php` (die Adresse `/admin/support` leitet weiter auf die Dokumentation um), das Partial `admin/partials/editorjs-inline-boot.php` und der Dienst `ContentLanguageCopyService`. Die Kopie DE→EN läuft wie bisher über „Nach Englisch kopieren“ in Beiträgen und Seiten (REFS-10, REFS-11, REFS-12).
- Unbenutzte Hilfsfunktionen `cms_admin_documentation_redirect()`, `cms_admin_theme_explorer_current_file()`, `cms_admin_orders_redirect()` und im Theme cms-default `meridian_get_category_post_count()` (REFS-14).
- Ungenutzte Sprachschlüssel in `de.yaml` und `en.yaml`: `Settings`, `Posts`, `Pages`, `forms.captcha.question`, `forms.inbox.manage_forms` sowie die doppelten Meldestatus `community.admin.reports.status_valid` und `community.admin.reports.status_invalid`. Die Schlüssel externer Plugins (`cms_events.*`, `cms_experts.*`, `cms_companies.*`, `cms_speakers.*`) bleiben, weil es noch keine Plugin-Kataloge gibt (REFS-15).

### Behoben
- Die Passkey-Registrierung meldet nur noch dann „Passkey erfolgreich registriert.“, wenn der Passkey gespeichert wurde. Bei einem Schreibfehler der Datenbank erscheint „Der Passkey konnte nicht gespeichert werden. Bitte erneut versuchen.“, bei einer ungültigen Antwort des Browsers „Der Passkey konnte nicht geprüft werden. Bitte erneut versuchen.“ (AUTH-03).
- Der öffentliche Checkout `/orders.php` (Ziel von `/order`) funktioniert wieder: Die Seite startet jetzt den normalen Systemstart mit Sitzung, Sicherheits-Headern und Hilfsfunktionen. Bisher scheiterte jede Bestellung an der Sicherheitsüberprüfung, und mit dem Standard-Theme brach die Kassenseite mit einem Fatal Error ab (RACE-01).
- Die Kassenseite hält die Content-Security-Policy ein (Inline-Styles werden wie auf allen anderen Seiten in Klassen überführt) und löst keine Sitzungsbereinigung mit der PHP-Standardlebensdauer mehr aus (RACE-01).
- Auf neuen Installationen fehlte die Tabelle `spam_blacklist`. Jede anonyme Kommentar- oder Formulareinsendung schrieb deshalb einen Datenbankfehler ins Fehlerprotokoll. Die Tabelle gehört jetzt zum Kernschema. Fehlt sie trotzdem, prüft der Antispam-Schutz ohne Sperrliste und protokolliert keinen Fehler. Eine ältere, bei Bedarf angelegte Sperrliste ohne eindeutigen Schlüssel verliert beim Update ihre exakten Duplikate und erhält den Schlüssel (RACE-06).
- Auf neuen Installationen fehlte die Tabelle `monitoring_trends`. Systeminfo und Monitoring-Seiten schrieben deshalb bei jedem Aufruf einen Datenbankfehler ins Fehlerprotokoll. Die Tabelle gehört jetzt zum Kernschema, und die Seiten fragen sie nur ab, wenn sie existiert (REFS-25).
- Ab 25.000 veröffentlichten Beiträgen brach der Sitemap-Aufbau ab; `/sitemap.xml` lieferte dann bei jedem Abruf einen leeren Index mit Status 200 und versuchte den Aufbau erneut. Jetzt wird der Fehlversuch gemerkt (neuer Versuch frühestens nach 15 Minuten), bis dahin gilt die letzte gültige Fassung, ohne sie antwortet `/sitemap.xml` mit 503 und `Retry-After`. Arbeitsverzeichnisse abgebrochener Läufe werden aufgeräumt. Ist `cache/` nicht beschreibbar, liegt der Fehlversuch-Marker im Web-Root (PERF-01).
- Bei nicht beschreibbarem Web-Root erzeugte das CMS die Sitemap bei jedem Abruf neu, auch für jede einzelne Teil-Sitemap das ganze Bundle (bei 28.400 Beiträgen rund 2,7 s je Abruf) (PERF-01).
- Adressen wie `/posts-1axml` oder `/sitemapaxml` lieferten den Inhalt der Sitemap-Datei; jetzt 404 (PERF-01).
- Der Broken-Link-Scan fand in Inhalten im Editor.js-Format keinen einzigen Link. Er liest jetzt die Texte und Link-Felder der Blöcke, lädt die Inhalte blockweise und meldet Links auf ältere, vorhandene Beiträge nicht mehr als defekt. Raw-HTML-Blöcke werden auch mit `<A HREF=…>` gelesen; Bildadressen (Bildblöcke, Karussell, Vorschaubild von Link-Karten) gelten nicht als Links (PERF-17).
- Der Canonical übernahm den aufgerufenen Pfad unverändert, auch mit abschließendem oder doppeltem Schrägstrich, alter Archiv-Basis oder dem Slug der anderen Sprache. Er entsteht jetzt aus der Permalink-Struktur (Beiträge), der eingestellten Archiv-Basis mit dem Slug der aktuellen Sprache (Kategorien, Schlagwörter) bzw. dem bereinigten Pfad. Bei einzelnen Beiträgen entfällt `?page=N` bzw. `?p=N` im Canonical (Beiträge sind nicht paginiert); Seiten behalten den Parameter (CORE-12).
- Die Seitenlinks der Beitragsliste (`?page=2`) zeigten immer Seite 1, weil die Liste nur `?p=N` las (CORE-01).
- Ein unbekannter Schlagwort-Slug (`/tag/gibt-es-nicht`) las alle veröffentlichten Beiträge samt Freitext-Schlagwörtern, bevor er 404 lieferte. Nach dem Datenbank-Update auf Schema v29 antwortet er sofort mit 404. Davor wird ein Fehltreffer je Slug gemerkt. Slugs mit mehr als 200 Zeichen sind immer sofort 404 und kommen nicht in diesen Merker (PERF-02).
- „Neueste Artikel“ der Landing-Page sowie „Neueste Beiträge“ und „Ähnliche Beiträge“ des Standard-Themes sortieren wie der Blog. Ein Beitrag ohne Veröffentlichungsdatum fehlte dort oder stand am Ende, bei gleichem Zeitpunkt war die Auswahl zufällig (CORE-07).
- Nach einem Import mit leerem Veröffentlichungsdatum blieben Blog, Startseite, Autorenarchiv und Feed dauerhaft bei der langsamen Sortierung ohne Index. Der tägliche Cron-Lauf gibt solchen Beiträgen jetzt ihren Erstellungszeitpunkt als Veröffentlichungsdatum (CORE-07).
- Wer einen Slug umbenennt und später zurückbenennt (a → b → a), erzeugt keine Weiterleitungsschleife mehr: Die alte Regel wird pausiert und der Inhalt ist wieder erreichbar. Weiterleitungsketten werden aufgelöst. Formular, Bearbeiten, CSV-Import und das Aktivieren einer pausierten Regel lehnen Regeln ab, die über bestehende Regeln auf sich selbst zurückführen. Scheitert das Anlegen der automatischen Regel, bleiben auch die übrigen Regeln unverändert (CORE-03).
- Bei einer Installation in einem Unterordner steht der Basispfad in der Weiterleitung vom `www`-Alias und von einer Hub-Domain nur noch einmal im Ziel (bisher `…/cms/cms/admin`) (AIHUB-12).
- 404-Seiten, die Sperre der Suche (429), Fehlerseiten und vorübergehende Weiterleitungen (etwa der Sprung zum Login bei privaten Inhalten) sind nicht mehr öffentlich cachebar. Ein vorgeschalteter Cache konnte sie bisher bis zu fünf Minuten für alle Besucher ausliefern (CORE-05).
- Fällt die Datenbank beim Aufruf einer Seite aus, antwortet das CMS mit 503 und `Retry-After` statt mit 404. Suchmaschinen werten die Seite so nicht als entfernt (CORE-10).
- Ein Wert, der sich nicht speichern lässt, hinterlässt keinen veralteten Eintrag mehr im Zwischenspeicher (CORE-15).
- Tabellenwartung (OPTIMIZE/REPAIR unter *Performance*, *Diagnose* und in `SystemService`), Tabellenkennzahlen, die Wartungsvorschau und die Zahl der CMS-Tabellen erfassten wegen `_` als LIKE-Platzhalter auch fremde Tabellen wie `cms2_posts`. Das Präfix gilt jetzt exakt (INJECT-02).
- Unter MySQL 8 fanden Tabellenwartung und Tabellenkennzahlen keine Tabellen, weil `information_schema` die Spaltennamen großgeschrieben liefert (INJECT-02).
- `StatusService::repairDatabase()` und `cleanupOverhead()` bearbeiteten jede Tabelle der Datenbank und setzten Namen ungeschützt in Backticks. Sie bearbeiten jetzt nur eigene Tabellen mit korrekt gequoteten Bezeichnern; ein Fehler endet als `WP_Error` statt als Ausnahme (INJECT-03).
- `Database::affected_rows()` lieferte nach `execute()`, `query()` und `delete()` den Wert des letzten `insert()`/`update()`; Lesehelfer ändern den Wert nicht mehr. Damit meldet das Löschen einer Landing-Page-Funktion wieder den Erfolg, und die Bereinigung verwaister Daten zählt die gelöschten Zeilen (CORE-06).
- Unter MySQL mit `NO_BACKSLASH_ESCAPES` wirkten `%` und `_` in Suchbegriffen als Platzhalter (INJECT-04).
- Der Systemstatus summierte Overhead und Größe über alle Tabellen der Datenbank. Auf einer gemeinsamen Datenbank blieb die Empfehlung „Overhead bereinigen“ deshalb stehen, obwohl die Aktion nur eigene Tabellen optimiert. Jetzt zählen nur eigene Tabellen (INJECT-02/03).
- Medienverwaltung, Einstellungen, Passkeys und SEO-Trends prüften das Vorhandensein ihrer Tabellen mit `SHOW TABLES LIKE`; eine fremde Tabelle wie `cmsxmedia` galt dort als die eigene. Die Prüfung vergleicht den Namen jetzt exakt (INJECT-02).
- Core-Update löschte unbekannte Dateien und Ordner im CMS-Verzeichnis (etwa `.well-known/` mit ACME-Challenges und `security.txt`) unwiderruflich und überschrieb eine angepasste `.htaccess` ohne Sicherung (UPD-01).
- Neuschreiben von `config/app.php` durch den Installer (Update, Neuinstallation) oder durch die Ersatzvorlage der Systemeinstellungen verwarf Konstanten, die die Vorlage nicht kennt, darunter `CMS_UPDATE_TRUST_ANCHORS`, `CMS_UPDATE_SIGNATURE_MODE` und `CMS_LOCK_PATH`; ein gesetzter Signaturzwang fiel dadurch weg. Solche Konstanten werden jetzt in den Block „Eigene Konstanten“ übernommen. Lässt sich eine Konstante nicht sicher übernehmen (Wert mit PHP-Variable, Definition nur unter einer Bedingung wie `if`/`else` oder `?:`, mehrfache Definition, `const` auf oberster Ebene), bricht das Schreiben mit einer Meldung ab und `config/app.php` bleibt unverändert, statt die Konstante ohne ihre Bedingung zu übernehmen (UPD-03).
- `build-public.php` löschte `RELEASE/PUBLIC/`, bevor es prüfte, ob Core-Manifest und Pakete vorhanden sind, und baute ohne Vollpaket stillschweigend weiter. Jetzt prüft es alle Eingaben zuerst, baut in einem Arbeitsordner und tauscht erst am Ende; ein fehlendes Vollpaket ist ein Fehler (UPD-08).
- `build-release.php --check` verglich die Prüfsumme des Update-Pakets nicht mit den Manifesten, sobald `RELEASE/365CMS-<v>-update.json` vorlag. Jetzt immer gegen alle vorhandenen Manifeste der Version (RELEASE, Vollpaket, `RELEASE/PUBLIC/core/365cms/update.json` und `manifest.json`, `CMS/update.json`) (UPD-09).
- Editor.js-Uploads und Theme-Logos bei eingeschalteten Datumsordnern (`organize_month_year`): Im Inhalt stand eine URL ohne Datumsordner (404, Größe 0), und EXIF/GPS-Entfernung, WebP und AVIF griffen nicht. Jetzt wird die tatsächliche Ablage verwendet (FILES-01).
- Bilder mit großgeschriebener Endung (`IMG_0001.JPG`) wurden unter `uploads/` als Download statt inline ausgeliefert und nicht gecacht; die Bildregeln in `uploads/.htaccess` und `.htaccess` beachten die Groß-/Kleinschreibung nicht mehr (FILES-06).
- Der Export von Seitentabellen (`/site-table/export/<id>/csv` bzw. `/json`) endete immer mit HTTP 500. Er liefert die Datei jetzt wieder aus (ACCESS-01).
- Inhaltsaustausch „Überschreiben“ leerte die Domains einer bestehenden Hub-Site, die Produktivdomain lieferte sie danach nicht mehr aus. Die Domains bleiben jetzt erhalten. Ein Paket mit ungültigem JSON überschreibt die vorhandene Hub-Site nicht mehr mit leeren Feldern, der Datensatz wird als fehlgeschlagen gemeldet (AIHUB-02).
- Mitgliedernachrichten wurden nie als gelesen markiert, der Zähler „ungelesene Nachrichten“ wuchs dauerhaft. Das Öffnen eines Threads markiert die empfangenen Nachrichten jetzt als gelesen (ACCESS-04).
- Auf frischen Installationen führte der Datenschutz-Link in Kontaktformular, Newsletter-Anmeldung, Cookie-Banner und Registrierung auf die nicht vorhandene Seite `/datenschutz` (404) (REFS-18).
- Datenschutz-Exportdateien blieben nach dem Löschen der Person bis zu 30 Tage liegen und ohne weitere Exporte unbegrenzt. Exportdateien einer Person mit `{` oder `}` in der E-Mail-Adresse wurden beim Löschen nicht gefunden (PRIV-03).
- Mit schwachem Schlüssel brach die Einrichtung der Authenticator-App (Mitgliederbereich *Sicherheit* und `/mfa-setup`) mit einer Fehlerseite ab; jetzt erscheint ein Hinweis mit dem Verweis auf Passkeys. Ein neuer Webhook-Empfänger blieb ohne Geheimnis aktiv stehen; jetzt wird er nicht angelegt, und *Webhooks* zeigt die Meldung mit der Abhilfe (PRIV-06).
- Standard-Theme: Der Sprunglink „Zum Inhalt springen“ setzt den Fokus in den Inhalt und den Hash; der nächste Tab landet nicht mehr im Header. Bei reduzierter Bewegung (`prefers-reduced-motion`) scrollen Sprunglink und Anker ohne Animation (THEME-03).
- Standard-Theme: Escape in einem Formularfeld (etwa im Kommentarfeld) holt den Fokus nicht mehr in den Suchknopf des Headers, auch nicht, wenn die Header-Suche noch offen ist (sie schließt dann, der Fokus bleibt im Feld); Suche und Mobilmenü werden nur geschlossen, wenn sie offen sind (THEME-04).
- Standard-Theme: Die Beschriftungen des Kommentarformulars (Name, E-Mail, Kommentar) sind mit ihren Feldern verknüpft; Screenreader nennen sie auch nach dem Tippen (THEME-05). Das Suchfeld in der Sidebar des Blogs hat einen zugänglichen Namen (THEME-09).
- Standard-Theme: Rahmen von Such-, Kommentar- und Formularfeldern erreichen mindestens 3:1 Kontrast (vorher 1,3:1). Die Laufzeit-CSS überschreibt `--rule-heavy` nicht mehr mit der Trennlinienfarbe; zu helle Customizer-Werte für den Eingaberahmen werden automatisch abgedunkelt, auch gegen eine angepasste getönte Fläche (Kommentarformular, Suchkopf der Suchseite) (THEME-08).
- Standard-Theme: Lange Wörter oder Adressen sprengen das mobile Layout nicht mehr, egal wo sie stehen: in Beitragstiteln, Schlagwörtern, Kategorien, Autorennamen oder in Kommentaren von Besuchern (Name und Text). Vorher lief bei 320 px jede Blog-, Archiv- und Suchseite seitlich über, sobald ein solcher Titel unter „Neueste Beiträge“ stand, und ein einziger Kommentar mit langer Adresse verbreiterte den ganzen Beitrag (THEME-13).
- Standard-Theme: Beiträge ohne Kategorie verlinkten auf die nicht vorhandene Seite `/kategorie/blog` (THEME-06).
- Tag-Archive: Die im Schlagwort gepflegte Beschreibung erscheint wieder auf der Tag-Seite und als Meta-Beschreibung; der Router hatte sie nicht an die Vorlage übergeben (THEME-25).
- Registrierungsformular des Standard-Themes (Modus „legacy“): Der Link „Nutzungsbedingungen“ führte ohne Seite `agb` ins 404; er erscheint nur noch, wenn die Seite veröffentlicht ist, unter `/en` in der englischen Fassung bzw. als deutsche Seite (THEME-11).
- Standard-Theme: Das RSS-Symbol im Footer erschien auch bei abgeschaltetem Feed; unter `/en` verlinkt es jetzt den englischen Feed, sofern Sprach-Feeds aktiv sind (THEME-19).
- Standard-Theme: Seiten unter `/en` verlinkten deutsche Standardziele und zeigten deutsche Beiträge mit deutschem Titel (CORE-04). Auch „Home“ in der Brotkrumenleiste normaler Seiten, „All articles“ und das Suchformular der Seitenleiste unter `/en/blog`, „Show all articles“ in der Kategorie- und Schlagwortübersicht, Suchformular, Seitenlinks und „Browse the blog“ auf der Suchseite sowie „Back to home“ auf der Fehlerseite verwenden jetzt die Adresse in der Sprache der Seite (`/en`, `/en/blog`, `/en/search`) (THEME-11).
- Suche unter `/en`: Treffer zeigten den deutschen Titel und Auszug von Beiträgen und Seiten, deutsche Typ-Bezeichnungen („Beitrag“, „Seite“, „Kategorie“) und verlinkten Kategorie- und Tag-Treffer auf das deutsche Archiv. Jetzt englischer Titel, Auszug bzw. Ausschnitt aus dem englischen Inhalt, Bezeichnungen aus dem Sprachkatalog (`search.type.*`) und Links auf `/en/category/<englischer Slug>` bzw. `/en/tag/<Slug>` (CORE-04).
- Auszüge in Listen zeigten bei Beiträgen ohne eigenen Auszug Editor.js-Rohdaten oder doppelt maskierte Zeichen (`&amp;quot;`) (THEME-01).
- `/sitemap` und `/authors` gaben Kopf und Fuß der Seite doppelt aus (THEME-02).
- Bei einer Installation im Unterordner (z. B. unter `/cms`) nannten die Seitentitel von `/sitemap`, `/authors`, Suche und Blog nur den Seitennamen (THEME-02).
- Ein leerer Logo-Text ließ Logo und Bildschirmleser-Namen leer; jetzt erscheint der Seitenname (THEME-07).
- Menüeinträge mit `mailto:`, `tel:`, Anker (`#…`) oder protokollrelativer Adresse wurden durch vorangestellte Website-Adresse unbrauchbar (THEME-18).
- Auf einer Beitragsseite ohne Beitrag folgt ein 404 statt einer Weiterleitung nach bereits begonnener Ausgabe (THEME-28).
- Toter Verweis auf eine nie erzeugte Datei `assets/css/local-fonts.css` entfernt; lokale Schriften lädt weiterhin der Core (REFS-26).
- Die Seitensuche findet „Straßenbau“ auch mit „STRASSENBAU“ oder „strassenbau“ und „Müller“ und „Mueller“ in beide Richtungen, mit und ohne Suchindex; die Beschreibung im Code nennt das tatsächliche Verhalten (CORE-11).
- Benutzerliste: `?page=1e20`, `?page=99999999999999999999` und negative Werte zeigen die erste bzw. letzte Seite. Vorher erschienen eine PHP-Warnung („not representable as an int“) und eine leere Liste (CORE-13).
- Die Badges für wartende Beiträge und Seiten zeigen die echte Zahl. Vorher war sie bei 200 je Typ gedeckelt (PERF-08).
- Die Kopfzeile der Kommentarliste zeigt die Gesamtzahl. Vorher stand dort immer „0 gesamt“ (PERF-13).
- Plugin cms-importer: „Nur Tabellen löschen“ löscht nur noch Tabellen, die der Importer angelegt hat. Hub-Sites samt Domains sowie im CMS angelegte oder kopierte Tabellen bleiben erhalten, auch eine von Hand angelegte Tabelle, auf die ein erneuter Import über denselben Slug zeigt, und der ID-Zähler wird nicht mehr zurückgesetzt. Bisher wurden alle Tabellen und Hub-Sites gelöscht und neue Tabellen erhielten alte IDs, auf die Beiträge noch per `[site-table]` oder `[hub-site]` verwiesen (AIHUB-01).
- Plugin cms-importer: WordPress-Exporte mit Inline-SVG in einem der ersten Beiträge werden nicht mehr als „Ungültiger Dateityp (image/svg+xml)“ abgewiesen. Echte SVG-Dateien mit der Endung `.xml` bleiben weiterhin gesperrt (AIHUB-04).
- Plugin cms-importer: „Nur Beiträge löschen“ und „Nur Seiten löschen“ entfernen jetzt auch Medien- und Block-Verwendungen, Freigabeverlauf, Vorschau-Links, Übersetzungsstand, Download-Verwendungen, Revisionen, Schlagwort-Zuordnungen und Kommentare der gelöschten Inhalte. Bisher blieben diese Zeilen verwaist zurück (AIHUB-05).
- Plugin cms-importer: Eine Bereinigung läuft nicht mehr neben einem laufenden Importschritt. Sie wird abgelehnt, solange ein Schritt läuft, und Importschritte warten, solange eine Bereinigung läuft. Offene Imports (zwischen zwei Schritten, pausiert oder unterbrochen), die schon Einträge verarbeitet haben, beendet eine Bereinigung; sie lassen sich danach nicht mehr fortsetzen und müssen neu gestartet werden. Bisher setzte „Fortsetzen“ sie mit dem alten Stand fort, sodass Beiträge per `[site-table]` auf eben gelöschte Tabellen verweisen konnten. Die Löschanweisungen eines Bereichs laufen in einer Transaktion, sodass ein Fehler keinen halb gelöschten Stand hinterlässt (AIHUB-06).
- Newsletter: Der eigene CSV-Export lässt sich unverändert wieder importieren. Bisher las der Import die Statusspalte des Exports als Thema (unbekannt, also Standardthema); Status, Thema und Sprache der Datei gingen verloren (CSV-01).
- Newsletter-Import: Abgemeldete und unzustellbare Adressen aus der Datei behalten ihren Status und erhalten keine Bestätigungsmail mehr (CSV-01).
- Fehlermeldungen der KI-Anbieter (OpenAI-kompatibel, Azure OpenAI, Ollama) zeigen bei Fehlerobjekten ohne Text nicht mehr „Array“ und erzeugen keine PHP-Warnung „Array to string conversion“; stattdessen erscheint der Fehlercode oder eine allgemeine Meldung, der HTTP-Status bleibt erhalten (AIHUB-15).
- Ollama: Liefert der Anbieter eine Antwort, deren Inhalt kein Text ist, meldet das CMS „keine verwertbare Antwort“, statt „Array“ als Modellausgabe weiterzugeben (AIHUB-15).
- Die KI-Kontingenttabelle wird nicht mehr auf jeder KI-Seite und bei jeder KI-Anfrage per `CREATE TABLE IF NOT EXISTS` geprüft; das erledigen Installation, Update und die Laufzeit-Schemaprüfung (AIHUB-14).
- Mediathek-Auswahl (Bild, Galerie, Bild + Text): Der Fokus liegt beim Öffnen im Dialog, Tab bleibt darin, Escape schließt, und der Fokus kehrt zu „Aus Mediathek wählen“ zurück, auch wenn die Mediathek nicht lädt (AJS-04).
- Enter auf „Aus Mediathek wählen“ und anderen Knöpfen der Medienblöcke öffnet die Auswahl, statt einen neuen leeren Absatz anzulegen (AJS-05).
- Dialog „Änderungen verwerfen?“ im Beitrags- und Seiteneditor: Fokus auf „Abbrechen“, Tab bleibt im Dialog, Escape schließt, der Fokus kehrt zu „Zurück zur Liste“ zurück (AJS-06).
- Wirft die Normalisierung eines Block-Typs beim Laden oder Einfügen einen Fehler, bleibt der Inhalt als Text-Absatz erhalten, statt leer geladen und beim nächsten Speichern verloren zu werden; die Browser-Konsole nennt den Blocktyp (AJS-01).
- Import/Export: Scheitert der Abruf des Ergebnisses (abgelaufene Sitzung, Fehlerseite, Meldung des Servers), zeigt die Seite eine Fehlermeldung und gibt die Schaltflächen wieder frei, statt stehen zu bleiben (AJS-07).
- Ein PDF der öffentlichen PDF-Ansicht (`?pdf=1`) konnte Bilder aus dem privaten Speicher (`private/…`) einbetten, wenn ein Beitrag sie per relativem Pfad referenzierte. Dompdf darf jetzt nur noch Dateien aus `uploads/` und `assets/` lesen, und jedes andere `<img>` wird vor dem Rendern entfernt (eingebettete Rasterbilder als `data:`-URI bleiben). Text wie `src=…` in `alt` oder `title` gilt dabei nicht als Bildquelle, und Bild-Attribute werden neu geschrieben, statt im Text ersetzt zu werden (DEPS-02).
- Ohne beschreibbares Cache-Verzeichnis schrieb HTMLPurifier bei jeder Anfrage eine PHP-Warnung `mkdir(): Permission denied` ins Log. Jetzt gibt es einmal je Prozess eine Warnung im Kanal `purifier` (DEPS-01).
- In-App-Dokumentation: Links mit Anker (`DATEI.md#abschnitt`) wurden zu einem toten „#“. Das betraf rund 140 Links. Sie öffnen jetzt das Dokument und springen zum Abschnitt (REFS-21).
- In-App-Dokumentation: Links aus dem Dokumentationsordner hinaus (z. B. auf `Changelog.md` oder die Planungsunterlagen) führten auf nicht vorhandene Dokumente der Admin-Ansicht. Jetzt öffnen sie die Datei im Repository auf GitHub, abgeleitet aus der Doku-Sync-Adresse (`CMS_DOCS_SYNC_ZIP_URL`). Ohne GitHub-Adresse erscheinen sie als reiner Text (REFS-21).
- Sicherheits-Audit: Die AntiSpam-Prüfung suchte ein Kontakt-Plugin, das seit 4.0 nicht mehr geladen wird. Bei abgeschaltetem AntiSpam und global deaktivierten Kommentaren meldete sie deshalb „OK“, obwohl aktive Formulare Einsendungen ohne die zentralen AntiSpam-Regeln annahmen. Jetzt meldet sie in diesem Fall eine Warnung, auf einer frischen Installation auch schon vor dem ersten Aufruf des Kontaktformulars (REFS-13).
- Dokumentation: `STRUCTURE.md` nennt Dompdf und seine Bibliotheken unter `CMS/assets/`; das nicht mehr vorhandene Verzeichnis `CMS/vendor/` ist gestrichen, `marketplace/` als Verzeichnis nur auf dem Marketplace-Host gekennzeichnet (REFS-03).
- Dokumentation: Der Plugin-Leitfaden beschreibt im Lebenszyklus kein Hochladen per ZIP mehr, sondern das Bereitstellen über Dateisystem oder Marketplace (REFS-06).
- Dokumentation: Die Kopfzeile der Tabellen-Dokumentation nennt die richtige CSRF-Aktion `admin_tables` (bis 4.3.5 fälschlich `admin_site_tables`) (REFS-07).
- Dokumentation: Tote Links in den Planungsunterlagen auf die entfernte Community-Roadmap und die Prüfberichte des Audits 4.2.0 verweisen auf den archivierten Git-Stand; die Plugin-Marketplace-Doku nennt die vorhandene Beispiel-Registry `RELEASE/PUBLIC/plugins/index.json` (REFS-16).
- Code-Kommentare verweisen auf die vorhandenen Spezifikationen in den Planungsunterlagen statt auf das entfernte Verzeichnis der Workflow-Spezifikationen (REFS-22).

### Sicherheit
- MFA-Zwang wirkte nicht für Konten, deren einziger zweiter Faktor ein Passkey ist: Mit Passwort, LDAP-Firmenkonto oder Microsoft-Anmeldung ohne MFA-Nachweis entstand eine volle Sitzung ohne zweiten Faktor, ein gestohlenes Passwort reichte. Jetzt verlangen diese Anmeldewege bei jedem Konto mit Authenticator-App oder Passkey mit Gerätesperre den zweiten Schritt unter `/mfa-challenge`, bevor eine Sitzung entsteht; das gilt auch für Passkey-Anmeldungen ohne Gerätesperre (AUTH-01).
- Fehlermeldungen der Passkey-Registrierung enthalten keine Ausnahmetexte der WebAuthn-Bibliothek oder der Datenbank mehr (AUTH-03).
- Der Checkout `/orders.php` beachtet den Wartungsmodus: Besucher erhalten wie auf allen anderen Seiten die Wartungsseite (HTTP 503), Bestellungen und Bestätigungsmails sind während der Wartung nicht möglich; Admins können weiter bestellen (RACE-01).
- Der Checkout sendet jetzt dieselben Sicherheits-Header wie alle anderen Seiten (CSP, X-Frame-Options, X-Content-Type-Options) und ein HttpOnly-Sitzungs-Cookie mit SameSite=Strict (RACE-01).
- Der Checkout lässt sich nicht mehr nutzen, um im Namen der Website frei formulierte Texte (z. B. Telefonnummern oder Links im Namensfeld) an fremde E-Mail-Adressen zu senden. Auch Buchstaben, die wie Punkt, Doppelpunkt oder Schrägstrich aussehen (z. B. „evilꓸcom“), und Wörter mit gemischten Schriften ergeben keinen Domainnamen in der Anrede (ACCESS-07).
- Delegierte Rollen mit `invoices.view` können Rechnungseinstellungen, Nummernkreise und Absenderdaten nicht mehr ändern und keine Rechnungen mehr anlegen oder stornieren (ACCESS-06).
- In den Statistiktabellen `page_views`, `core_web_vitals` und `feature_usage` stehen keine rohen Sitzungskennungen mehr, sondern ein nicht umkehrbarer Besucherschlüssel (`vk1:…`, HMAC mit einem aus `AUTH_KEY`/`SECURE_AUTH_KEY` abgeleiteten Schlüssel; neuer Dienst `VisitorKey`). Vorhandene Werte stellt das Datenbank-Update auf Schema v29 um. Bisher konnte, wer die Statistik-Tabellen, eine Sicherung oder einen Datenbankabzug lesen konnte, damit eine noch laufende Sitzung übernehmen. Die Besucherzählung bleibt gleich (PRIV-01).
- Formular-Rückmeldungen nach einem Kommentar (Erfolg oder Fehler) werden nur dem jeweiligen Besucher und nie aus einem öffentlichen Zwischenspeicher ausgeliefert (PERF-06).
- Eine Wiederherstellung kann Tabellen anderer Anwendungen oder Installationen in derselben Datenbank nicht mehr löschen oder auf einen alten Stand zurücksetzen (INJECT-01).
- Archivprüfung vor einer Datei-Wiederherstellung: Namen, die sich nur in Groß-/Kleinschreibung oder Unicode-Form unterscheiden, gelten als doppelt, und nach dem Entpacken wird jeder Eintrag gegen Größe und CRC32 des Archivs geprüft. So überschreibt auf Dateisystemen ohne Unterscheidung kein Eintrag still einen anderen (FILES-07).
- Protokolle und Diagnose-Ausgaben maskieren im Freitext weitere Geheimnisformate. Ob ein Name vor `=`, `:`, `=>` oder `] =>` ein Zugangsdatum ist, entscheidet jetzt dieselbe Regel wie für Kontextschlüssel, also auch `smtp_pass`, `hmac_key`, `otp_code`, `jwt`, `nonce`, `session_id`, `license_key`, JSON-Schlüssel und PHP-Array-Ausgaben (`'db_pass' => '…'`, `[db_pass] => …`); dazu Kopfzeilen wie `Cookie:` und `X-Hub-Signature-256:`, `define('…PASS…', …)` und bekannte Token-Formate (Stripe, AWS, Slack, GitHub, GitLab, Slack-/Discord-Webhooks). Alle Muster laufen in linearer Zeit, auch bei sehr langen Werten. Scheitert die Musterprüfung trotzdem, wird der ganze Text ersetzt statt ihn unmaskiert zu protokollieren (UPD-05).
- `CMS/update.json` ist über das Web nicht mehr abrufbar (`.htaccess`, nginx-Beispiel in der Installationsanleitung) (UPD-10).
- Staging- und Rollback-Ordner des Updaters (`365cms_upd_stage_*`, `365cms_upd_backup_*`) tragen von Anfang an eine `.htaccess` mit `Require all denied`. Beim Core-Update liegt der alte Stand dafür eine Ebene tiefer in `365cms_upd_backup_<hex>/root/`, damit die gesicherte alte `.htaccess` unverändert bleibt und der Ordner trotzdem gesperrt ist. `.htaccess` sperrt die Ordner in `plugins/` und `themes/` zusätzlich über den Namen, das nginx-Beispiel überall; Sicherungen `.htaccess.bak-*` werden nicht ausgeliefert. Für den Notweg per FTP gilt jetzt: Inhalt von `365cms_upd_backup_<hex>/root` zurückkopieren (FILES-08).
- Unter Apache erhalten Dateien aus `uploads/` dieselbe strenge CSP wie im nginx-Beispiel (`script-src 'none'`, `object-src 'none'`, `base-uri 'none'`, `form-action 'none'`), außer bei Antworten, die bereits eine `Content-Security-Policy-Report-Only` tragen (Debug-Modus) (FILES-09).
- Die vom CMS erzeugte `uploads/.htaccess` ersetzte bisher die strengere mitgelieferte Fassung: `shell.PHP`, `.user.ini` und andere versteckte Dateien waren nicht gesperrt, `MultiViews` blieb an, und ohne `mod_authz_core` griff keine Sperre. Die erzeugte Datei enthält jetzt dieselben Regeln wie die mitgelieferte (FILES-03).
- Der Medienimport (Export/Import) folgt keinem symbolischen Link mehr, der unter `uploads/` den Namen der Zieldatei trägt, und überschreibt damit keine Dateien außerhalb von `uploads/`. Kann die Zwischendatei nicht im Zielordner angelegt werden, bricht der Import der Datei ab, statt über das System-Temp-Verzeichnis zu schreiben (FILES-11).
- Link-Vorschau und Bild per URL im Editor (`fetch_link`, `fetch_image`) sind je Konto begrenzt: Mitglieder 30, Administratoren 120 Abrufe in 10 Minuten, darüber antwortet `/api/media` mit 429 (INJECT-05).
- Seitentabellen lassen sich anonym und von Mitgliedern nur noch exportieren, wenn sie in einem öffentlich sichtbaren Inhalt eingebunden sind (veröffentlichte Beiträge und Seiten, aktive Wissensdatenbank-Einträge, Hub-Sites oder öffentlich eingebundene Tabellen). Tabellen in Entwürfen, geplanten oder gelöschten Inhalten und nicht eingebundene Tabellen liefern 404. Format und Export-Schalter werden vor dieser Prüfung ausgewertet, sodass Anfragen auf Tabellen mit abgeschaltetem Export keine Suche über die Inhalte auslösen. Administratoren können weiterhin jede Tabelle exportieren (ACCESS-02).
- Über das Empfängerfeld der Mitgliedernachrichten ließ sich prüfen, ob eine E-Mail-Adresse registriert ist und zu welchem Konto sie gehört, auch bei privaten Profilen. Das ist nicht mehr möglich (ACCESS-03).
- `/api/v1/pages/<slug>` lieferte angemeldeten Mitgliedern die vollständige Datenbankzeile mit internen Spalten (`page_meta_json`, `author_id`, Fristen, Papierkorbdaten). Ohne `manage_pages` gibt der Endpunkt jetzt nur die Spalten der Seitensuche aus (ACCESS-05).
- Der Platzhalter „Bild entfernt“ verriet über kodierte Pfadanteile (`%2e%2e`), ob eine Datei außerhalb des Upload-Ordners existiert, und ersetzte auch Bilder fremder Server, deren Pfad wie ein Mitgliedsordner aussah; solche Adressen werden nie ersetzt (PRIV-05).
- Ohne `CMS_ENCRYPTION_KEY` und mit Platzhaltern (oder leeren Werten) in `AUTH_KEY`/`SECURE_AUTH_KEY` ist der Schlüssel für gespeicherte Geheimnisse öffentlich ableitbar. Neue Geheimnisse (verschlüsselte Einstellungen, TOTP, Webhook-Geheimnisse) werden dann nicht mehr gespeichert; Sicherheits-Audit und Systemstatus melden den Zustand als kritisch und weisen darauf hin, dass verschlüsselte Backups mit diesem Schlüssel nicht geschützt sind (sie werden weiter erstellt) (PRIV-06).
- Der Login-Name erscheint nirgends mehr als Autor: weder im Standard-Theme noch in Blog, Kategorie- und Schlagwortlisten, Einzelbeitrag, Vorschau, auf der Autorenseite (`/author/…`, Überschrift und Titel) oder im RSS-Feed. Ohne eigenen Autorennamen am Beitrag und ohne Anzeigenamen des Kontos erscheint „Redaktion“ bzw. „Editorial team“ (THEME-16).
- Farben, Längen, Schriftstapel und Social-Links aus dem Customizer werden auch bei der Ausgabe geprüft; ältere ungültige Werte fallen auf die Vorgabe zurück bzw. entfallen (THEME-17).
- Zwischengespeicherte Sprachkataloge unter `cache/lang/` tragen im Namen eine Prüfsumme mit dem Schlüssel der Installation; fremde oder veraltete Dateien in diesem Ordner werden nie eingebunden (PERF-24).
- Ratenlimits halten auch bei gleichzeitigen Anfragen: Die Prüfung belegt ihren Platz vor dem Zählen, statt erst nach getaner Arbeit zu zählen, und zählt dabei unter einer Datenbanksperre (außer bei API, Suche und Anmeldung), sodass genau das Limit durchkommt. Betroffen sind Registrierung, Passwort-Reset, Suche, Passkey-Login, API, Zahlungen, Bestellformular, Formulare, E-Mail-Bestätigung und E-Mail-Änderung. Vorher kamen alle parallelen Anfragen durch, die vor dem ersten Eintrag prüften (im Test 30 von 30 statt 5) (RACE-02).
- Passwort-Reset und erneuter Versand der Bestätigungsmail: Die Grenzen je Konto (5 Reset-Anfragen, 3 Bestätigungsmails) und je Reset-Link (5 Versuche) halten auch bei gleichzeitigen Anfragen von vielen IP-Adressen. Vorher gingen im Test bis zu 17 statt 5 Reset-Mails an dasselbe Postfach (RACE-02).
- Kommentare: Die Grenze von 5 Kommentaren in 15 Minuten je IP bzw. E-Mail-Adresse wird vor dem Speichern reserviert und hält so auch bei gleichzeitig gesendeten Kommentaren (vorher bis zu 8) (RACE-02).
- Bestellformular: Jeder Bestellversuch zählt vor dem Anlegen der Bestellung, nicht erst bei Erfolg (RACE-02).
- Ratenlimits zählen IPv6-Adressen je /64-Netz. Bisher konnte ein Anschluss mit jeder Adresse seines Netzes neu anfangen (AUTH-04).
- Newsletter: Die Bestätigungsmail je Empfänger (höchstens eine je 10 Minuten) wird vor dem Versand atomar beansprucht und bei einem Versandfehler wieder freigegeben; parallele Anmeldungen derselben Adresse lösen nur noch eine Mail aus. Wer sich abmeldet und innerhalb von 10 Minuten wieder anmeldet, bekommt sofort eine neue Bestätigungsmail mit gültigem Link (RACE-03).
- Newsletter-Anmeldung: Die Grenze von 6 Versuchen je IP und Stunde zählt atomar in der Datenbank statt im Datei-Cache (CORE-16).
- SEO-Assistent und Inhaltsassistent entschärfen nach dem Dekodieren von Entitäten auch ungeschlossene Tags (z. B. `&lt;img src=x onerror=…` ohne `>`); Vergleiche wie „Ladezeit <2 s“ bleiben dabei als Text erhalten, auch in übersetzten Titeln und Kurzfassungen (AIHUB-11).
- Ein gespeicherter API-Key wird nach einem Wechsel des Endpunkt-Hosts nicht mehr an den neuen Host gesendet; auch ein neu angelegter Anbieter mit fremdem Host erhält keinen alten Typ-Schlüssel. Scheitert das Verwerfen des Schlüssels, bleibt der alte Endpunkt gespeichert (AIHUB-09).
- Kostenbremse: Eine einzelne Übersetzungsanfrage kann nicht mehr über 200 kostenpflichtige Anbieter-Aufrufe auslösen (AIHUB-08).
- Zeitleiste und Vorfallsanzeige bereinigen ihre Textfelder beim Laden und beim Einfügen aus der Block-Zwischenablage mit denselben Regeln wie Absätze; Ereignis-Attribute wie `onerror` aus fremden Daten werden im Editor nicht mehr ausgeführt. Ihre Stylesheets und die Vorschau laden auch mit den minifizierten Block-Skripten (AJS-01, PERF-15).
- Link-Panel: `/\host` und `\\host` (auch mit Tabulator oder Zeilenumbruch) gelten wie im Browser als externer Link und werden als `//host` gespeichert; das gilt auch für die Ersatzregel, wenn `editor-init.js` fehlt (AJS-09).
- Fehlermeldungen im Seitenpanel von Kategorien und Schlagwörtern zeigen Details als Text statt als HTML (AJS-12).
- Editor.js-Inhalte und die Profil-Biografie speicherten auf Servern mit libxml ab 2.14 aktives Markup, wenn es in Rohtext-Elementen wie `<xmp>`, `<noembed>`, `<noframes>`, `<title>` oder `<plaintext>` steckte (z. B. `<xmp><img src=x onerror=…></xmp>`). Die Standardausgabe bereinigte es erneut, eigene Renderer, Plugins oder API-Nutzer konnten es aber ungefiltert ausgeben. Solche Hüllen werden jetzt samt Inhalt verworfen, ebenso der Inhalt eines erlaubten `<iframe>` (XSS-01).
- Tief verschachteltes HTML (z. B. 40 000 ineinander geschachtelte `<div>` in der Profil-Biografie eines Mitglieds) kostete mit dem neuen HTML5-Parser beim Speichern und bei jedem Aufruf der Autorenseite mehrere Sekunden CPU. Der Sanitizer und die Linkregel für Anzeigen schätzen die Tiefe jetzt vorab in linearer Zeit und schreiben Fragmente über 512 Ebenen flach neu, bevor sie geparst werden (XSS-01).
- Der HTMLPurifier-Definitionscache fällt nicht mehr auf das gemeinsame Temp-Verzeichnis (`<temp>/365cms-htmlpurifier`) zurück. Auf Servern mit gemeinsamem `/tmp` konnte ein anderer lokaler Benutzer dort eine Definition ablegen, die `<script>` durchließ oder beim Einlesen per `unserialize()` Objekte einschleuste. Ohne beschreibbares `cache/htmlpurifier` wird jetzt nicht gecacht (DEPS-01).
- Der Dompdf-chroot umfasst nur noch `uploads/` und `assets/` statt der ganzen Installation (DEPS-02).

**Upgrade-Hinweise**

- Schema v29: Das Update hebt das Schema von v28 auf v29 (neue Tabellen `spam_blacklist` und `monitoring_trends`, falls noch nicht vorhanden, die Spalte `post_tag_rel.sort_at`, neue Indizes und die Datenübernahmen). Manuelles SQL ist nicht nötig. Nach dem Einspielen der Dateien das Datenbank-Update ausführen: *System → Updates* oder `php CMS/cli.php schema:update --backup`. Kleine Installationen mit höchstens 5 000 Beiträgen, Kommentaren, Schlagwort-Zuordnungen und Statistikzeilen pro Tabelle sind schon nach dem ersten Seitenaufruf vollständig. Größere Installationen führen das Datenbank-Update am besten auf der Konsole aus; der Aufbau der Indizes auf `posts`, `comments`, `post_tag_rel` und `media` und die Übernahmen auf `page_views`/`core_web_vitals` können einige Minuten dauern. Über *System → Updates* kann der Webserver oder Proxy den Lauf vorher abbrechen; das schadet nicht, weil alle Schritte wiederholbar sind, der Lauf muss dann aber erneut gestartet werden. Bis dahin zeigen `schema:status` und die Updates-Seite die offenen Teile (`index:…`, `option:schema_v29_…`), der Alarm `schema.pending` ist aktiv, und Blog, Archive, Feed sowie Autoren-, Kommentar- und Tag-Listen sind auf großen Datenbeständen langsamer; ein unbekannter Schlagwort-Slug wird bis dahin einmal je Slug im Freitext gesucht.
- Das Update auf 4.3.6 führt noch der Updater von 4.3.5 aus. Der Schutz eigener Dateien im CMS-Verzeichnis, die Sicherung `.htaccess.bak-<Version>` und die Sperre der Staging- und Rollback-Ordner greifen deshalb erst bei Updates, die von 4.3.6 aus gestartet werden. Vor dem Update auf 4.3.6 `.well-known/`, `robots.txt`, `.user.ini`, Verifizierungsdateien von Suchmaschinen, eigene Dateien und Ordner im CMS-Verzeichnis und eine angepasste `.htaccess` sichern und danach zurückkopieren; eigene Anpassungen der `.htaccess` (`RewriteBase`, Weiterleitungen, PHP-Werte) in die neue Datei übernehmen. Bei späteren Updates meldet Vorabprüfung bzw. Warnzentrale eine `.htaccess.bak-<Version>`, bis sie nach dem Übernehmen gelöscht ist.
- Theme `cms-default` 1.2.0 wird mit dem Core-Paket ausgeliefert und setzt 365CMS 4.3.6 voraus (`min_cms_version`).
- Ein Code-Rückfall auf 4.3.5 läuft gegen das v29-Schema weiter, sein Datenbank-Update verweigert aber den Schema-Downgrade. Neue Aufrufe schreibt der alte Code wieder mit roher Sitzungskennung. Die Besucherschlüssel lassen sich nicht in Sitzungskennungen zurückverwandeln; wer `AUTH_KEY`/`SECURE_AUTH_KEY` ändert, erhält für dieselbe Sitzung danach andere Besucherschlüssel (wirkt nur auf die Zählung eindeutiger Besucher über den Wechsel hinweg). Einträge der Funktionsnutzung derselben Sitzung vom selben Tag werden bei der Umstellung zusammengefasst.
- Schlagwörter aus der alten Freitextspalte `posts.tags` erscheinen nach dem Update als echte Schlagwörter in der Schlagwortverwaltung; die Freitextspalte bleibt unverändert. Alte Adressen solcher Schlagwörter mit Akzent im Namen (vorher `/tag/caf` für „Café“) liefern danach 404; das Schlagwort heißt wie im Beitragseditor (`/tag/cafe`). Wer solche Adressen erhalten will, legt eine Weiterleitung an.
- nginx: Die Regeln aus der Installationsanleitung übernehmen (Sperre von `CMS/update.json`, der Ordner `365cms_upd_stage_*`/`365cms_upd_backup_*` und der Sicherungen `.htaccess.bak-*`; CSP für `uploads/`). Gespeicherte Sitemap-Dateien, auch die neuen Teile, liefert `try_files $uri` wie bisher direkt aus; für diese statischen Dateien gelten die Cache-Header des Webservers. Unter nginx gelten die Regeln aus `uploads/.htaccess` nicht.
- `cron.php` als Webserver-Benutzer einrichten (`crontab -u www-data -e` bzw. `sudo -u www-data php …/cron.php`); ein Lauf als root ergibt ab 4.3.6 Warnung und Alarm `cron.as_root`.
- `config/app.php`: Konstanten, die die Vorlage nicht kennt, stehen nach dem nächsten Neuschreiben (Installer-Update, Ersatzvorlage der Systemeinstellungen) im Block „Eigene Konstanten“ am Dateiende. Verwendet eine solche Konstante eine PHP-Variable im Wert, bricht das Schreiben mit einer Meldung ab; den Wert dann als festen Wert eintragen. Eine Neuinstallation über `install.php` bei bestehender Installation braucht erfüllte MFA-Pflicht, `manage_settings` und die erneute Passworteingabe.
- Release-Betreiber: `build-public.php` braucht jetzt das Vollpaket (sonst `--no-full`) und ein Manifest, dessen `checksum_sha256` zum Update-Paket passt. `core/core-root-entries.json` muss bei neuen Einträgen auf oberster CMS-Ebene gepflegt werden, sonst bricht `build-release.php` ab.
- Anmeldung: Konten mit einem Passkey mit Gerätesperre (in der Datenbank `user_verified = 1`) müssen nach der Anmeldung mit Passwort, LDAP oder Microsoft ohne MFA-Nachweis jetzt den zweiten Schritt bestätigen, auch ohne MFA-Zwang für ihre Rolle und ohne Authenticator-App. Die Bestätigung geht mit dem Passkey, einem Backup-Code oder dem Code der Authenticator-App; wer weder Passkey noch Backup-Codes zur Hand hat, braucht einen Admin (`user:mfa-reset`). Nutzer mit Passkey vorab darauf hinweisen und Backup-Codes empfehlen. Passkeys, die vor 4.1.0 ohne bekannte User Verification registriert wurden (`user_verified` leer), zählen erst nach dem ersten Passkey-Login mit Gerätesperre als Faktor. Die Passkey-Abfrage braucht HTTPS und eine korrekte `SITE_URL`; ohne Passkey-Unterstützung zeigt `/mfa-challenge` den Code-Weg. Ein beim Update offener Tab mit dem Passkey-Formular unter *Sicherheit* muss neu geladen werden.
- Plugins oder Themes, die nach der Anmeldung auf genau `/member` als Ziel prüfen, sehen jetzt die Startseite des Mitgliederbereichs (`/member/dashboard` bzw. `/member/profile`). Ein ausdrücklich mitgegebenes Ziel (`?redirect=…`) bleibt unverändert.
- Rechnungen: Rollen außer `admin` mit `invoices.view` (z. B. für die Buchhaltung) verlieren das Erstellen, Stornieren und erneute Senden von Rechnungen sowie den Zugriff auf die Rechnungseinstellungen. Wer das weiter erlauben will, erteilt unter *Benutzer → Rollen & Rechte* zusätzlich `invoices.manage` (für die Einstellungen `manage_settings`); eine automatische Übernahme gibt es nicht.
- Checkout: `/orders.php` war seit seiner Einführung nicht benutzbar. Nach dem Update sind Bestellungen wieder möglich, sobald die Kernmodule *Aboverwaltung* und *Bestellungen* aktiv sind und ein aktives Paket existiert. Vor dem Veröffentlichen des Bestell-Links Paketpreise, AGB- und Widerrufsseiten und die Zahlarten prüfen. Bestellbestätigungen laufen über die Mail-Warteschlange, deren Cron laufen muss.
- Sitemaps: Große Websites erhalten statt `posts.xml` (bzw. `images.xml`, `en-posts.xml` …) nummerierte Teile `posts-1.xml`, `posts-2.xml` …. Bei Suchmaschinen eingereicht bleibt nur `/sitemap.xml`; direkt eingereichte Teil-Sitemaps auf den Index umstellen. Neue Dateien im Cache-Verzeichnis (`cache/sitemap-last/`, `cache/sitemap-failed.json`, bei nicht beschreibbarem Web-Root `cache/sitemap-bundle/`; ist `cache/` nicht beschreibbar, `.sitemap-failed.json` und `.sitemap.lock` im Web-Root) dürfen gelöscht werden; *Sitemap neu generieren* oder `php CMS/cli.php sitemap:regenerate` erzwingt einen Aufbau. Die Reihenfolge der Einträge hat sich geändert, die englische Startseite erscheint als `/en` statt `/en/`.
- Blog und Archive: Eigene Themes mit Seitenlinks `?p=N` funktionieren weiter; neue Links verwenden `?page=N`, für die englische Liste mit dem Pfad aus `buildLocalizedPath('/blog', $locale)`. Eigene Beitragsabfragen eines Themes nutzen dieselbe Reihenfolge: `(new \CMS\Routing\ThemeArchiveRepository())->postSortKey('p') . ' DESC, p.id DESC'`. Blogseiten hinter der letzten Seite liefern jetzt 404 statt 200.
- Plugins, die die CSRF-Ausnahme des Cores für den M365-Lizenzvergleich (`/<route_slug>` und `/<route_slug>/eu-vergleich`) oder die festen Adminseiten `CMS_M365Azure_Admin_Pages`, `CMS_M365Landing_Admin_Pages`, `CMS_M365MATRICES_Admin_Pages` genutzt haben, melden sich über `cms_csrf_exempt_public_routes` (mit eigener Signaturprüfung) bzw. `cms_plugin_admin_page_fallback` oder `add_menu_page()` in `cms_admin_menu` an. Ohne Anpassung lehnt der Core POSTs auf diese Routen ohne Formular-Token mit 404/403 ab, und die Adminseiten zeigen „Plugin-Adminseite nicht gefunden“. Themes mit Favoriten-Schaltfläche (PHINIT-Theme bis 1.7.34) melden das Formular über den Filter `cms_public_form_persistent_token` an (Rückgabe `['action' => …, 'token' => …]`). Themes mit eigenem Customizer verwenden die CSRF-Aktion `theme_customizer`; der Filter `phinit_head_meta_data` liefert keine Meta-Daten mehr.
- Weiterleitungen: Schleifen aus früheren Rückbenennungen bleiben beim Update stehen. Unter *SEO → Weiterleitungen* nach zwei Regeln suchen, die gegenseitig aufeinander zeigen, und die Regel pausieren oder löschen, deren Quelle der aktuelle Slug ist. Seiten und Beiträge, deren deutscher Slug bereits dem EN-Slug eines anderen Inhalts gleicht, meldet der Editor beim nächsten Speichern mit „Dieser Slug ist bereits vergeben.“; dann einen der beiden Slugs ändern.
- Hub-Domains: Wer Login, Admin oder Mitgliederbereich über eine Hub-Domain aufgerufen hat, landet jetzt auf der Hauptdomain und meldet sich dort einmal neu an. Die neue Autoload-Option `site_table_hub_domain_map` wird automatisch aufgebaut; nach Änderungen an Hub-Domains direkt in der Datenbank gilt die neue Domain spätestens nach 5 Minuten oder nach dem nächsten Speichern im Admin.
- Reverse-Proxy und CDN: Fehlerantworten und 302-Weiterleitungen tragen jetzt `Cache-Control: private, no-store`; Regeln, die 404-Seiten bewusst zwischenspeichern, greifen nicht mehr. Für 304-Antworten braucht ein vorgeschalteter Cache die Header `ETag` und `Last-Modified`; sie dürfen nicht entfernt werden.
- `cache/` muss für den Webserver beschreibbar sein (wie bisher). Neu entstehen dort `post-views.buffer` und `post-views.flushed` (Aufrufzähler; vorgemerkte Aufrufe schreibt der nächste Beitragsaufruf nach Ablauf der Minute), `cache/lang/` (Sprachkataloge), `cache/search-scan-<n>.lock` und `cache/db_runtime_exists_<präfix><hash>.flag`. „Cache leeren“ entfernt die Sprachkataloge und Sperren gefahrlos, berührt die Existenz-Datei aber nicht: Wer Tabellen oder Spalten außerhalb des CMS (z. B. per phpMyAdmin) oder über eine eigene PDO-Verbindung ändert, ruft danach `Database::flushSchemaCache()` auf oder führt `php cli.php schema:update` aus; sonst gilt der alte Stand höchstens eine Stunde bzw. fünf Minuten. `CMS/cache/htmlpurifier/` muss für den PHP-Benutzer beschreibbar sein, sonst arbeitet HTMLPurifier ohne Definitionscache; ein vorhandenes `<temp>/365cms-htmlpurifier` kann gelöscht werden.
- `Database::getPdo()` und `getConnection()` liefern jetzt ein `CMS\Db\SchemaTrackingPdo` (Unterklasse von `PDO`). Code, der die exakte Klasse vergleicht (`get_class($pdo) === 'PDO'`), auf `instanceof PDO` umstellen. Code, der `affected_rows()` nach `execute()`, `query()` oder `delete()` liest, erhält jetzt die tatsächliche Zahl der Zeilen. Eigene Plugins, die `LIKE` über eine eigene PDO-Verbindung ausführen, verwenden `cms_escape_like($wert, '!')` mit `ESCAPE '!'`; über `Database` ist `NO_BACKSLASH_ESCAPES` jetzt immer aus.
- Sicherungen: Liegen mehrere Anwendungen oder Installationen in einer Datenbank, enthalten neue Sicherungen nur noch die Tabellen mit dem eigenen Präfix (ohne `DB_PREFIX` bleibt es bei allen Tabellen). Fremde Tabellen künftig selbst sichern (z. B. `mysqldump`). Ältere Sicherungen spielt das CMS ohne fremde Tabellen ein und nennt sie; übersprungene Anweisungen aus Dumps anderer Werkzeuge (`USE andere_db`, `CREATE TRIGGER`, Routinen) bei Bedarf von Hand einspielen.
- Symlinkte `uploads/`, `themes/` oder `plugins/`: Nach einer Wiederherstellung mit 4.3.4 oder 4.3.5 kann an Stelle des Links ein lokaler Ordner stehen und der Link in einem Rückfall-Verzeichnis `.365cms_restore_rollback_*` liegen. Den Link von Hand wiederherstellen und Dateien, die seitdem im lokalen Ordner entstanden sind, in das Linkziel übernehmen. Für die Wiederherstellung muss das Linkziel für den Webserver-Benutzer beschreibbar sein und Platz für das 1,1-Fache des entpackten Inhalts haben.
- Medien: Bei eingeschalteten Datumsordnern (*Medien → Einstellungen → Ablage*) Fehlablagen reparieren: unter *Medien → Medien-Werkzeuge* den Verwendungsindex neu aufbauen, `php cli.php media:repair-paths --dry-run` ausführen, die Treffer prüfen, danach `php cli.php media:repair-paths`. Als „mehrdeutig“ oder „im Datumsordner selbst verwendet“ gemeldete Dateien bleiben liegen und müssen von Hand zugeordnet werden. Plugins können keine Konsolenbefehle im Namensraum `media:` mehr anmelden.
- `uploads/.htaccess` wird beim ersten Aufruf nach dem Update einmal neu geschrieben (Kennzeile `# 365CMS uploads-policy v2`); eigene Ergänzungen in dieser Datei gehen dabei wie bisher verloren und gehören in die Serverkonfiguration oder die Haupt-`.htaccess`. Ein vorhandener Ordner `uploads/.elfinder` wird nicht mehr ausgeliefert und kann gelöscht werden.
- Mitglieder, deren Editor.js-Bilder zusammen mit ihren Dateien das Upload-Kontingent (Standard 200 MB) bereits überschreiten, können erst nach dem Löschen von Dateien wieder hochladen. Bei Bedarf `CMS_MEMBER_UPLOAD_QUOTA_MB` in `config/app.php` erhöhen oder auf `0` setzen.
- Seitentabellen ohne gespeicherten Schalter `allow_export_csv` zeigen keinen CSV-Link mehr (zum Wiedereinschalten die Tabelle öffnen, „CSV-Export erlauben“ setzen und speichern). Export-Links funktionieren für Besucher nur noch, wenn die Tabelle in einem veröffentlichten Inhalt eingebunden ist.
- Mitglieder schreiben neue Nachrichten nur noch an Benutzernamen; Nachrichten an E-Mail-Adressen, Anzeigenamen oder Konto-IDs werden mit „gesendet, sofern …“ quittiert, aber nicht zugestellt. Konten mit Profil-Sichtbarkeit „privat“ sind für neue Kontakte nicht mehr anschreibbar. Plugins, die `MessageService::getMessage()` aufgerufen haben, stellen auf `getThread()` um.
- Clients von `/api/v1/pages/<slug>` ohne `manage_pages` erhalten nur noch `id`, `slug`, `slug_en`, `title`, `title_en`, `excerpt`, `content`, `content_en`, `featured_image`, `meta_title`, `meta_description`, `status`, `created_at`, `updated_at` und `published_at`.
- Datenschutz: Das endgültige Löschen eines Kontos löscht die Ordner `uploads/member/user-<id>/` und `uploads/editorjs/user-<id>/` samt Medieneinträgen unwiderruflich; Bilder, die bleiben sollen, vorher in einen anderen Medienordner verschieben. Das Löschen unter *Benutzer* löst jetzt `dsgvo_delete_data` aus (je Löschung genau einmal). Unter *Recht → Rechtstexte* die Datenschutzerklärung zuordnen und veröffentlichen; ein eingetragenes `/datenschutz` gilt nur noch, wenn es diese Seite veröffentlicht gibt. Die neuen Löschregeln `sessions`, `password_resets`, `login_attempts` und `email_tokens` laufen ab dem nächsten täglichen Cron und können auf älteren Installationen beim ersten Lauf viele Zeilen löschen; Fristen lassen sich über `cms_data_retention_days` verlängern (Mindestwerte 1 bzw. 2 Tage) oder mit `0` abschalten.
- Schwacher Schlüssel: Meldet das Sicherheits-Audit „Kein sicherer Schlüssel konfiguriert“, in `CMS/config/app.php` einen zufälligen `CMS_ENCRYPTION_KEY` setzen (z. B. Ausgabe von `php -r "echo bin2hex(random_bytes(32));"`). Bis dahin lassen sich verschlüsselte Einstellungen, TOTP und Webhook-Geheimnisse nicht neu speichern; vorhandene Werte bleiben lesbar und werden beim nächsten Seitenaufruf auf den neuen Schlüssel umgestellt.
- Standard-Theme: Eingabefelder haben einen dunkleren Rahmen (`#8a887f`); wer eine eigene „Trennlinien-Farbe“ gesetzt hat, bekommt für `--rule-heavy` den Standard `#c8c6bc` (anpassbar unter *Farben → Kräftige Linien*). Ein gesetzter Seitenhintergrund färbt auch die Browserleiste mobiler Browser. Die beiden neuen Customizer-Werte gelten ohne Speichern mit ihrem Standard.
- Child-Themes und eigene Vorlagen von `cms-default`: `meridian_excerpt()` gibt jetzt unescapten Klartext zurück und muss bei der Ausgabe mit `htmlspecialchars()`/`esc_html()` maskiert werden. Overrides von `blog-single.php` oder `blog.php` übernehmen die neuen IDs (`comment-author-<id>`, `comment-email-<id>`, `comment-text-<id>`) mit `<label for>` bzw. das `aria-label` des Sidebar-Suchfelds. Code, der sich auf entfernte Skriptteile von `theme.js` verlassen hat (`#cookieBanner`, `.share-btn--copy`, `#readingProgress`, `img[data-src]`, `.nav-item.has-dropdown`), bringt eigenen Code mit. `style.css` setzt `overflow-wrap: anywhere` auf `body`; eigene Flex-Zeilen mit kurzen Beschriftungen brauchen `flex-wrap: wrap` oder `flex-shrink: 0`. Overrides von `login.php`, `register.php` oder `forgot-password.php` setzen am Passwort-Umschalter `data-label-show` und `data-label-hide`. Kind-Themes, die `meridian_get_category_post_count()` brauchen, definieren die Funktion selbst. Eigene Vorlagen, die `header.php`/`footer.php` selbst einbinden, meldet die Theme-Prüfung als Fehler.
- Standard-Theme, Inhalte: Gespeicherte Menüs bleiben unverändert; Ziele wie `/blog` bekommen unter `/en` kein Sprachpräfix (dafür das Ziel im Menü-Editor für die englische Fassung anlegen). Ein gespeicherter Anmelde-Eintrag im mobilen Menü wird ausgeblendet, solange der Kopf den Link zeigt. Unter `/en` erscheinen auf Startseite, Blog und Archiven nur noch Beiträge mit englischer Fassung. Paginierte Archive geben wieder `rel="prev"`/`rel="next"` aus (abschalten unter *SEO → Technisches SEO → Pagination-SEO*), Tag-Seiten zeigen die gepflegte Beschreibung. Konten ohne Anzeigenamen erscheinen öffentlich als „Redaktion“; Themes und Plugins, die den Autornamen selbst abfragen, verwenden `cms_post_author_name_sql()` statt `users.username`. Ein leerer Logo-Text zeigt den Seitennamen (kein Logo-Wort: Logo-Typ „Bild“). Das Newsletter-Widget zeigt einen Button zur Anmeldeseite statt eines Eingabefelds. Der Autorenkasten zeigt nur einen öffentlich freigegebenen Profiltext. Ungültige ältere Customizer-Werte (z. B. `red`, Links mit `javascript:`) bleiben gespeichert, werden aber ignoriert und beim nächsten Speichern gemeldet.
- Suchindex nach dem Update neu aufbauen: *Werkzeuge → Suchindex → Neu aufbauen* oder `php CMS/cli.php search:reindex`. Bis dahin und ohne Index funktioniert die Suche weiter, liest aber die ganze Tabelle (jetzt mit Zeitlimit).
- Eigene Themes: `CommentService::getApprovedForPost($postId)` ohne weitere Argumente liefert weiter alle freigegebenen Kommentare; seitenweise gibt es `getApprovedPageForPost($postId, $seite)` mit dem Parameter `cpage`. Themes, die Editor.js-Markup ohne `EditorService::renderContent()` bzw. `EditorJsRenderer::render()` ausgeben, setzen den Filter `cms_editorjs_content_styles` auf `true`.
- Admin-Listen: Beim ersten Aufruf des Dashboards normalisiert `DashboardService` vorhandene Bestellstatus einmalig auf Kleinschreibung ohne Leerzeichen. Lesezeichen mit `?page=` funktionieren weiter. `TablesModule::getListData()` und `OrdersModule::getData()` liefern ohne die neuen optionalen Parameter die erste Seite mit 50 Einträgen statt der neuesten 200; das Browser-Blättern im Tabellenfuß entfällt. Plugins, die das Markup der Kommentarliste auswerten, finden Aktionen über `#commentRowActionForm` mit `data-comment-action`/`data-comment-id` und Symbole über `<use href="#cms-li-…">`.
- Plugin cms-importer: Beim ersten Aufruf nach dem Update legt das Plugin einmalig seine Tabellen an bzw. prüft sie und speichert `cms_importer_db_version`. Tabellen aus Importen vor 4.3.6 erkennt „Nur importierte Tabellen löschen“ über ihre Import-Zuordnung; fehlt sie (Import-Verlauf gelöscht), bleiben die Tabellen stehen. Begonnene Schritt-Imports lassen sich weiter fortsetzen; der Zwischenspeicher liegt unter `uploads/import/.step-cache/` (gesperrt wie `uploads/import/`) und wird nach Abschluss, mit „Importer-Verlauf löschen“ und nach 7 Tagen ohne Fortsetzen entfernt. Offene Imports, die vor dem Update begonnen wurden, beendet erst eine Bereinigung nach dem Update; wer vorher bereinigt und danach einen alten Import fortgesetzt hat, prüft die Beiträge auf `[site-table]`-Verweise ohne Tabelle.
- Missbrauchsschutz: Ratenlimits für IPv6 zählen je /64-Netz; Geräte hinter einem gemeinsamen /64 (Firmen-, Hotel- oder Campusnetz) teilen sich ein Limit, Einträge von vor dem Update zählen bis zum Ablauf ihres Zeitfensters einzeln. Die IP-Grenze der Newsletter-Anmeldung liegt jetzt in `cms_login_attempts` (Aktion `newsletter_subscribe`) und beginnt neu. Admin-Aktionen („Bestätigungsmail erneut senden“, Speichern eines unbestätigten Abonnenten, Import) senden ohne die 10-Minuten-Sperre. Mit Captcha `pow` oder `image` kommen Besucher ohne JavaScript nach drei gelösten Rechenaufgaben je IP und Stunde nicht mehr durch (Abhilfe: Verfahren `math` oder eigene Schranke als 6. Parameter von `CaptchaService`). Newsletter-Dateien mit Kopfzeile brauchen eine Spalte `email` oder `E-Mail`. Über der Grenze je Zieladresse der E-Mail-Änderung entsteht `user.email_change_requested` mit `address_limited: true` und `link_sent: false`.
- KI: Das neue Kontingent nutzt die vorhandene Tabelle `ai_quota_usage` (Bereich `user_daily_provider_calls`, Standard 1.000 Provider-Aufrufe je Benutzer und Tag); wer viel blockweise übersetzt, prüft den Wert unter *KI-Einstellungen → Quotas*. Sehr große Einzelblöcke mit vielen kurzen Segmenten (z. B. Tabellen mit über 1.600 Zellen) werden mit einer Meldung abgelehnt; solche Blöcke vor der Übersetzung teilen. Wer den Endpunkt eines Anbieters auf einen anderen Host umstellt, gibt den API-Key im selben Formular neu ein. Ein API-Key nur unter dem alten Typ-Schlüssel (z. B. `openai_api_key`) wird beim ersten Host-Wechsel oder beim Anlegen eines weiteren Anbieters dieses Typs als eigener Schlüssel der bisherigen Anbieter gespeichert. `use_ai_*` bleiben in der Standardrolle Redakteur vergeben, wirken aber weiter nur für Admins.
- Admin-Assets: Die minifizierten Dateien kommen mit dem Update-Paket. Wer eigene Anpassungen in `CMS/assets/css/admin*.css`, `editor-ui.css`, `js/admin*.js`, `js/editor-*.js` oder `js/editor-blocks/*.js` vornimmt, bekommt die geänderte Quelle ausgeliefert, bis die `.min`-Datei mit `CMS\Services\AdminAssetMinifier::writeAll()` neu erzeugt ist; `define('CMS_ASSETS_MINIFIED', false);` lädt immer die Quellen und die vollständige Icon-Datei. Eigene Admin-Seiten, die Symbole aus Daten oder einer Symbolauswahl zeigen, setzen `'icons_full' => true` in `page_assets`. Überschreibungen von Editor-Selektoren (`.editorjs-*`, `.cms-editorjs-*`, `.cms-link-props*`) brauchen gegebenenfalls einen spezifischeren Selektor, weil die Regeln jetzt in `editor-ui.css` nach den Seiten-Stylesheets laden. Block-Skripte können eine Funktion `normalize` mitgeben; `window.CmsEditorSanitize.html()` bereinigt HTML mit den Inline-Regeln des Editors. Bestehende Links ohne Schema und ohne führendes `/` zeigt das Link-Panel als ungültig an. Konsolenausgaben des Editors: `CMS_DEBUG` einschalten.
- Bibliotheken und PDF: Wer per FTP oder rsync ohne Löschen aktualisiert, löscht `CMS/assets/masterminds-html5/bin/` und `CMS/assets/dompdf/phpunit.xml` von Hand. PDF-Ansicht und Rechnungs-PDFs betten nur noch Bilder aus `uploads/` und `assets/` (bzw. per gleicher Website-URL dorthin) sowie eingebettete Rasterbilder ein. Gespeicherte Editor.js-Inhalte werden nicht migriert; beim nächsten Speichern bereinigt der neue Sanitizer sie (`&nbsp;` und `<tbody>` können sich in der gespeicherten Form ändern, Rohtext-Hüllen verlieren ihren Inhalt).
- Plugins, die entfernte Klassen oder Funktionen aufrufen (`SupportModule`, `ContentLanguageCopyService`, `cms_admin_documentation_redirect()`, `cms_admin_theme_explorer_current_file()`, `cms_admin_orders_redirect()`, `meridian_get_category_post_count()`), brechen mit einem Fatal Error ab. Ersatz: `cms_admin_documentation_redirect_url()`, `cms_admin_theme_explorer_current_file_context()`, `cms_admin_orders_redirect_to('/admin/orders')`, für die Sprachkopie `copyGermanToEnglish()` in `PostsModule` und `PagesModule`. Entfernte Sprachschlüssel liefern den Schlüssel selbst als Text. Während eines Hook-Laufs registrierte Callbacks mit höherer Priorität laufen jetzt schon im selben Lauf.
- Die Zeile „AntiSpam Runtime aktiv“ im Sicherheits-Audit kann von „OK“ auf „Warnung“ wechseln (abgeschalteter AntiSpam mit aktiven Formularen einschließlich des eingebauten Kontaktformulars, Schutzstufe „niedrig“ oder Rate-Limit 0). Abhilfe: *Sicherheit → Anti-Spam* aktivieren oder die Schutzstufe anheben.
- Die In-App-Dokumentation verlinkt Ziele außerhalb der Dokumentation auf GitHub (Standard `PS-PhinIT/365CMS.DE`, Branch `main`); mit eigener GitHub-Archivadresse in `CMS_DOCS_SYNC_ZIP_URL` in dieses Repository, sonst als reiner Text. Eigene Formulare gegen `/admin/site-tables` verwenden wie bisher das Token `admin_tables`.
- Wer von Hand aktualisiert: Pakete und Prüfsummen liegen unter `RELEASE/PUBLIC/` (`core/365cms/` und `SHA256SUMS`); prüfen mit `cd RELEASE/PUBLIC && sha256sum -c --ignore-missing SHA256SUMS`.

**Bekannte offene Punkte**

- Entscheidungen für 4.4: harte Sperre von `cron.php` als root mit `CMS_CRON_ALLOW_ROOT` (F8-5), Zeitzone der Einstellungen für die ganze Website (F8-4, CORE-09), KI-Funktionen für Redakteure mit Kontingent je Rolle (F8-8; `use_ai_rewrite` und `use_ai_summary` prüft noch keine Stelle), kein Dunkelmodus im Standard-Theme. `cms_device` wird bewusst nicht durchgesetzt (F8-3).
- Der MFA-Zwang prüft an der Konto-Weiche weiterhin, ob ein Faktor vorhanden ist, nicht, mit welchem Faktor die Sitzung begann; ein künftiger neuer Anmeldeweg muss `Auth::requiresSecondFactor()` ebenfalls aufrufen.
- Checkout: Ein Name aus reinen Buchstaben erscheint weiter in der Anrede (gekürzt auf 60 Zeichen); kein Double-Opt-in für Gastbestellungen. Die Kassenseite läuft nicht über den Router (`cms_before_route` sieht sie nicht). Verschiedene Postfächer desselben Empfängers zählen getrennt.
- Aufrufe mit abschließendem oder doppeltem Schrägstrich werden nicht per 301 auf die kanonische Adresse umgeleitet, nur der Canonical ist bereinigt. Der Broken-Link-Scan prüft weiter nur die je 1.000 zuletzt geänderten Seiten und Beiträge.
- Schreiber ohne den Hook `cms_after_post_save` (Importe, Inhaltsaustausch, Zusammenführen von Schlagwörtern) lassen `post_tag_rel.sort_at` leer, ein importierter Beitrag ohne Veröffentlichungsdatum lässt die öffentlichen Listen ohne Index sortieren; beides füllt der tägliche Cron-Lauf, bis dahin richtig, nur langsamer.
- Vorgemerkte Beitragsaufrufe schreibt nur der nächste Beitragsaufruf, nicht der Cron. Die Liste „Beliebt“ der Startseite ändert sich für Browser mit ETag erst nach der nächsten Inhaltsänderung oder spätestens nach 12 Stunden. Autorenseiten erhalten keine ETags. Das Buchungs-Plugin `cms-booking` nutzt weiter den festen Admin-Fallback des Cores.
- Bestehende `LIKE ?`-Abfragen im Core nutzen weiter `cms_escape_like()` mit Backslash ohne `ESCAPE`-Klausel (korrekt, weil jede Verbindung `NO_BACKSLASH_ESCAPES` entfernt). Reste im Linkziel einer symlinkten Wiederherstellung räumt die Aufräumprüfung nicht auf. Trigger, Routinen und Ereignisse aus Dumps anderer Werkzeuge spielt die Wiederherstellung nicht ein. Die Prüfung auf Namen, die sich nur in Groß-/Kleinschreibung unterscheiden, ist nur auf Linux getestet.
- Der Schutz eigener Dateien im CMS-Verzeichnis wirkt erst ab einem Update, das der 4.3.6-Updater ausführt (siehe Upgrade-Hinweise). Konstanten, deren Wert PHP-Variablen nutzt, verhindern das automatische Neuschreiben von `config/app.php`.
- `media:repair-paths` findet nur Pfade aus dem Verwendungsindex und verschiebt Dateien an den verwiesenen Pfad, statt die URLs umzuschreiben. Die Abrufgrenze für Link-Vorschau und Bild per URL greift nicht, wenn der Datenbankzugriff fehlschlägt.
- Mitgliedernachrichten: Keine Tagesgrenze für neue Empfänger (nur das Versandlimit von 30 Nachrichten je 10 Minuten). Shortcodes von Seitentabellen in wiederverwendbaren Blöcken oder Plugin-Inhalten gelten nicht als öffentlich eingebunden.
- Optionales Hashing von Adressen abgemeldeter Newsletter-Abonnenten ist nicht umgesetzt. Verschlüsselte Backups werden bei schwachem Schlüssel weiter erstellt, sind damit aber nicht geschützt. Der Platzhalter „Bild entfernt“ greift nur für Editor.js-Bildblöcke.
- Standard-Theme: Untermenüs bleiben ein Link mit Untermenü (kein eigener Aufklapp-Knopf). Impressum, Datenschutz und „Über uns“ ohne englische Fassung werden unter `/en` als deutsche Seite verlinkt. Die Autorenseite ist weiterhin auch unter `/author/<login-name>` erreichbar, die Admin-Beitragsliste zeigt ohne Anzeigenamen den Login-Namen. Seitenweise Kommentare gibt es nur in `cms-default`.
- Die Seitensuche findet Inhalte, die ohne Hook geändert wurden und älter als zwei Stunden sind, erst nach dem stündlichen Abgleich oder einem Neuaufbau. Glossar-Änderungen per eigenem SQL ohne `invalidateLinkingVersion()` wirken nach höchstens 60 Sekunden.
- Für `comments.post_date` und `pages.created_at` gibt es keinen Index (Filesort, bei 100.000 Kommentaren unkritisch). Die Mitglieder-Übersicht braucht 35 Abfragen bei einem Budget von 35.
- Plugin cms-importer: Version 3.2.2 bleibt unverändert, obwohl sich das Plugin mit 4.3.6 geändert hat.
- Ratenlimits von API, Suche und Anmeldung zählen ohne Datenbanksperre (nie mehr als das Limit, an der Grenze knapp zu streng); auf Galera ohne `GET_LOCK` gilt das für alle Aktionen. Die Captcha-Rechenaufgabe steht als Klartext im HTML. Die Meldung über der Grenze je Zieladresse verrät, dass kürzlich jemand diese Adresse angefragt hat.
- KI: Die Obergrenze von 40 Anbieter-Aufrufen je Anfrage ist fest; das KI-Dashboard zeigt das neue Kontingent noch nicht. Ein Endpunktwechsel auf demselben Host behält den Schlüssel.
- Nach jeder Änderung an einer minifizierten Admin-Quelle müssen die `.min`-Dateien und die Icon-Teilmenge neu erzeugt werden (die Test-Suite meldet veraltete Fassungen). `AssetOptimizerService::minifyJs()` für Theme-Assets entfernt Zeilenumbrüche weiterhin ohne Rücksicht auf die automatische Semikolon-Einfügung.
- Bibliotheken: Der Kopfkommentar des CommonMark-Bündels nennt noch `.github/deps/`; Quelle und Build-Weg von `editorjs/link.umd.js` liegen nicht im Repository (nur die SHA-256 ist dokumentiert); die Upstream-Archive liegen nur im privaten Repository der Maintainer. `PurifierService` nutzt für die Link-Nachbearbeitung weiter `\DOMDocument::loadHTML()`.
- Die Schlüssel externer Plugins bleiben im Core-Sprachkatalog, bis Plugin-Kataloge geladen werden können. Der Mitgliederbereich der Community zeigt die Auswahl beim Erledigen von Meldungen mit festen deutschen Texten.
- Die bisherigen Einzelindizes `post_tag_rel.idx_tag_id` und `spam_blacklist.idx_type` sind durch die neuen zusammengesetzten Indizes abgedeckt und können in einer späteren Schema-Version entfallen.
- Archivierte Verweise auf frühere Git-Stände prüft die Suite `functions` nur, wenn `git` verfügbar ist.
- Aus 4.3.5 weiter offen: Bildschirmleser-Stichprobe (Link-Panel, 42X-04, AP-14.3), Seitenaufteilung des Medienordners, Suchen unter Last und Lauf hinter nginx/PHP-FPM, Kennzeichnung „Anzeige“ für Seiten. Bewusst offen, weil ein Mensch, ein Zugang oder ein Schlüssel des Betreibers nötig ist: Ed25519-Schlüssel des Betreibers (42X-06, Pakete weiter unsigniert), Abgleich der CodeQL-Alarme in der GitHub-Ansicht (AP-15), Theme-Patch im externen Theme (42X-01).

## [4.3.5] - 2026-12-27

### Hinzugefügt
- Editor: Link-Eigenschaften. Links lassen sich nachträglich bearbeiten: Adresse, Titel, „In neuem Tab öffnen“ und Linkbeziehung (`rel`) mit Schnellwahl „Standard (folgen)“, „Nicht folgen“ (`nofollow`), „Bezahlt / Werbung“ (`sponsored`), „Nutzerinhalt“ (`ugc`) und weiteren Werten unter „Erweitert“, dazu „Link entfernen“ und „Öffnen“. Das Panel öffnet sich, wenn der Zeiger kurz über einem Link steht, mit Strg+K (macOS ⌘+K) bei Cursor im Link oder markiertem Text, auf Touch-Geräten über den Knopf „Link-Eigenschaften“ und über „Link“ in der Auswahl-Leiste (bisher eine Eingabeaufforderung des Browsers). Gilt in allen Textblöcken von Beiträgen, Seiten, Wissensdatenbank und den übrigen Editor.js-Editoren; Änderungen lassen sich mit Strg+Z zurücknehmen. Der Fokus bleibt im Panel, Escape schließt es (ein per Zeiger geöffnetes Panel, ohne den Cursor zu versetzen), Antippen eines Links auf Touch-Geräten öffnet kein Panel, Hinweise kommen über eine Live-Region. Neues Core-Modul `CMS/assets/js/editor-link-properties.js` (Plan L-03 bis L-08).
- Editor: Button und Link-Karte speichern auf Wunsch eine Linkbeziehung `nofollow`, `sponsored` oder `ugc` (`data.rel`); die Ausgabe setzt sie vor `noopener noreferrer`. Blöcke ohne Angabe rendern unverändert (L-07).
- Beiträge: Kennzeichnung „Anzeige“. Im Panel *Veröffentlichung* steht unter dem Aktualisierungsdatum die Gruppe „Gesponserter Beitrag (Anzeige)“ mit Label (Anzeige, Werbung oder Gesponsert), Auftraggeber, Website des Auftraggebers (nur `http`/`https`) und eigenem Hinweistext. Gespeichert wird in `post_meta_json` unter `_cms.sponsored`, ohne Schemaänderung. Die Beitragsliste hat den Filter „Anzeige“ (`?sponsored=1`) und ein Badge neben der ID. Enthält ein nicht gekennzeichneter Beitrag einen Link, Button oder eine Link-Karte mit `sponsored`, zeigt die Checkliste einen Hinweis mit Sprungmarke, der nichts blockiert (S-02 … S-12).
- Kennzeichnung „Anzeige“, Rechte und Protokoll: Setzen und Ändern darf, wer den Beitrag bearbeiten darf; das Entfernen bei veröffentlichten und geplanten Beiträgen braucht `posts.publish`, sonst bleibt die Kennzeichnung bestehen und die Speichermeldung sagt das. Jede Änderung schreibt den Audit-Eintrag `post.sponsored_changed` (Entfernen mit Schwere *warning*).
- Kennzeichnung „Anzeige“, Ausgabe: Externe Links gekennzeichneter Beiträge erhalten beim Ausgeben `rel="sponsored"` und, nach der neuen Einstellung `seo_sponsored_add_nofollow` unter *SEO → Technisch* (Standard an), zusätzlich `nofollow`. Interne Links, `mailto:`, `tel:` und Anker bleiben unverändert, das gespeicherte JSON auch. Das Theme cms-default zeigt ein Badge an allen Stellen des Update-Badges und über dem Titel der Einzelansicht, eine kompakte Form in Seitenleiste, verwandten Beiträgen und auf der 404-Seite, und am Inhaltsanfang einen Hinweiskasten mit dem Auftraggeber (weißer Text auf Rostrot, Kontrast 7,3:1). Nicht gekennzeichnete Beiträge werden byte-gleich ausgegeben.
- Kennzeichnung „Anzeige“, Suchmaschinen und Feeds: Das JSON-LD enthält `sponsor` (Organization mit Name und Website). Im RSS-Feed beginnt der Titel mit „Anzeige: “, das Label steht zusätzlich als `<category>`. In `news.xml` fehlen gekennzeichnete Beiträge standardmäßig (Schalter unter *SEO → Sitemap*, `seo_sitemap_news_exclude_sponsored`).
- *SEO → Technisch*: Sichtbarer Hinweis „(Werbung)“ bzw. „(Advertising)“ hinter Links mit `rel="sponsored"` in nicht gekennzeichneten Inhalten (`seo_sponsored_link_marker`, Standard aus). Der Hinweis entsteht beim Ausgeben (D435-18).
- API: `GET /api/v1/admin/posts` liefert je Beitrag `sponsored` und `sponsored_label`.
- Für Plugins und Themes: Filter `cms_post_sponsorship`, `cms_sponsored_badge_html` und `cms_link_rel_policy`, Kernhelfer `cms_post_sponsorship()` und `cms_post_sponsored_badge()`.
- Sicherheits-Audit: Zeile „Reste abgebrochener Updates“. Arbeitsverzeichnisse `365cms_upd_stage_*` und `365cms_upd_backup_*`, die älter als 6 Stunden sind und zu keinem Tauschjournal gehören, ergeben eine Warnung, ein offenes Tauschjournal ist kritisch (Audit 4.2 AP-09.3 INFO-4).
- Konsole: `status` meldet dieselben Reste unter `data.update_leftovers` (Name, Art, Alter in Stunden, `has_files`) und als Warnung (Audit 4.2 AP-09.3 INFO-4).
- Release-Werkzeuge `RELEASE/tools/build-release.php`, `build-public.php` und `sign-update.php` liegen wieder im Repository (mit 4.3.4 zwischenzeitlich entfernt). `build-release.php --check=<version>` prüft ohne die lokalen Zwischendateien die Pakete in `RELEASE/PUBLIC/core/365cms/` und gleicht das Manifest im Vollpaket mit Version und Prüfsumme des Update-Pakets ab. Die Zwischendateien `RELEASE/365CMS-<version>-*` stehen in `.gitignore`.
- Nachtrag zu 4.3.4: Konstante `UserService::ROLE_SOURCE_SSO` für die Quelle `'sso'` des Hooks `user_role_changed`; ein Rollen-Mapping der Entra-Anmeldung, das nur die Schreibweise der Rolle ändert, löst wie bei allen anderen Quellen kein `user_role_changed` mehr aus (Audit 4.2 42X-09).

### Geändert
- Kategorieseiten (`/kategorie/…`) lesen nur noch die Beiträge der Kategorie und ihrer Unterkategorien über die Indizes von `category_id` und `cms_post_category_rel` und laden ganze Zeilen nur für die angezeigte Seite (50.000 Beiträge, Kategorie mit 9.900 Beiträgen: Liste 640 → 35 ms auf MariaDB 10.11, unter 8 parallelen Aufrufen p95 7,7 s → 0,5 s). Bei gleichem Datum steht der neuere Beitrag (höhere ID) zuerst (Audit 4.2 NEW-01).
- Kategorie-Feed (`/feed?category=…`) und Kategoriefilter der Admin-Beitragsliste (`/api/v1/admin/posts?category=…`) lesen die Beiträge ebenso über die Indizes `idx_category` und `idx_category_id` statt mit einer abhängigen Unterabfrage je Beitrag. Ergebnis, Anzahl und Reihenfolge sind unverändert, geprüft mit EXPLAIN auf MariaDB und MySQL 8.0 (Audit 4.2 NEW-01).
- Formulare: Die Liste der Eingänge liest Formulartitel und -schlüssel als Unterabfragen auf den Primärschlüssel statt per `LEFT JOIN`; auch MySQL 8.0 nimmt die Reihenfolge dann aus dem Index (150.000 Eingänge: 579 → 65 ms). Der CSV-Export blättert in Stapeln zu 500 über Eingangsdatum und ID statt mit `LIMIT … OFFSET` und wächst linear (150.000 Eingänge: rund 4 s statt Abbruch nach über 200 s) (Audit 4.2 AP-12.2).
- Theme cms-default: Die restlichen festen deutschen Texte erscheinen in der Seitensprache, unter `/en/` also englisch: „Lesen →“, „Weiterlesen“, „Seite n“ und „Suche: …“ im Seitentitel, Brotkrumen „Startseite“, Archiv-, Kategorie-, Schlagwort- und Autoren-Fallbacks, Standardkategorie „Allgemein“, Feature-Kästen der Startseite, Hinweise der Landing-Page, Beschriftungen der Seitenleiste sowie Platzhalter und Beschriftung des Newsletter-Felds. Texte aus Customizer, Widgets, Menüs und Plugins bleiben wie eingegeben; ein unveränderter deutscher Standardtext aus dem Customizer wird übersetzt (`meridian_setting_text()`). `meridian_t()` nimmt optional eine Sprache an. Der Text des Update-Badges kommt aus `theme.post.update_badge` (weiterhin „[UPDATE]“) (Audit 4.2 AP-14.5).
- Wissensdatenbank: Das Link-Werkzeug der Inline-Leiste öffnet dasselbe Panel wie die übrigen Editoren und ersetzt das Plugin „Hyperlink“. `sponsored`, `ugc` und „gleicher Tab“ bleiben jetzt auch in Tabellen und Listen erhalten.
- Editor-Sanitizer: Links behalten im Editor nur Adressen mit erlaubtem Schema, `target` nur `_blank`/`_self` und `rel` nur Werte aus der gemeinsamen Allowlist (`LinkRelPolicy::ALLOWED_REL`, gleiche Liste für Speichern, Rendern, HTMLPurifier und Editor). Der `title` eines Links ist auch beim Speichern über Formular, Schnittstelle oder Import reiner Text mit höchstens 160 Zeichen.
- Inhaltsaustausch (Export/Import): `content_updated_at` wird für Beiträge und Seiten mitgenommen. `_cms.sponsored` wird beim Import geprüft und bereinigt, `set_by` ist das importierende Konto; Seiten übernehmen `_cms` nicht. Fehlt die Kennzeichnung „Anzeige“ beim Import mit „Überschreiben“ im Datensatz, entfernt der Import sie wie der Editor: bei veröffentlichten Beiträgen nur, wenn das importierende Konto Beiträge veröffentlichen darf, sonst bleibt sie; ungültiges Meta-JSON lässt sie stehen. Jede Änderung per Import schreibt `post.sponsored_changed` mit der Quelle `import`.
- Vorlagenfelder (`meta_fields` der Beitrags-Templates) dürfen nicht mehr mit `_` beginnen. Mitglieder-Entwürfe können die Kennzeichnung „Anzeige“ weder setzen noch entfernen.
- Update-Vorabprüfung „Signaturprüfung Core-Updates“: Sind alle hinterlegten Schlüssel abgelaufen oder widerrufen, nennt der Hinweis neben `RELEASE/tools/sign-update.php verify` auch den Abgleich der SHA-256 des Vollpakets mit `full_package_sha256` aus dem Update-Feed für unsignierte Pakete.
- Dokumentation: Manuelles Update mit den Paketen unter `RELEASE/PUBLIC/core/365cms/` und der Prüfung `sha256sum -c --ignore-missing SHA256SUMS` in `RELEASE/PUBLIC/` (die Dateien `365CMS-<version>-SHA256SUMS.txt` gibt es seit 4.3.4 nicht mehr); der nginx-Hinweis in den Übersichten der README und der Dokumentation nennt neben `cli.php` auch `update-recover.php`. Verweise auf die entfernten Dateien `.github/workflows/security.yml`, `.github/dependabot.yml` und `.github/deps/` entfernt; tote Links auf `RELEASE/README-4.3.3.md` ersetzt.
- Tests: Die Suite `core-performance` hat einen Lasttest außerhalb der Community (`CMS_TEST_LOAD=1`: 50.000 Beiträge, 30.000 Formulareingänge, 22 Seiten mit je 40 Aufrufen, 8 gleichzeitig) und prüft EXPLAIN von Formulareingängen, Kategoriearchiv, Kategorie-Feed und Admin-Beitragsliste auch auf MySQL 8.0; parallele Läufe überschreiben sich nicht mehr. `schema-upgrade` holt die Ausgangspakete 4.0.0 und 4.1.8 auch im flachen Checkout aus einem festen Commit. `security` gleicht die gebündelten Bibliotheken mit der Doku statt mit den entfernten Manifesten ab, `release-package` prüft die Pakete und den Core-Feed unter `RELEASE/PUBLIC/` (Audit 4.2 AP-10, AP-12, NEW-02, NEW-03).
- Nachtrag zu 4.3.4: Webhooks: Wird ein Empfänger wieder eingeschaltet, gibt das CMS die noch offenen Zustellungen aus der inaktiven Zeit mit „Vor dem Wiedereinschalten angelegt.“ auf, statt sie nachträglich zu senden (Audit 4.2 AP-08 08.7).

### Entfernt
- Das Editor.js-Plugin `editorjs-hyperlink` (`CMS/assets/editorjs/hyperlink.umd.js`) mit seinem Eintrag unter *Diagnose → Assets*, in den Drittanbieter-Hinweisen und den Lizenzen. Ersatz ist das Inline-Werkzeug `cmsLink` (`window.CmsLinkInlineTool`) aus `editor-link-properties.js`.

### Behoben
- Editor: Die Linkbeziehungen `sponsored` und `ugc` gingen beim Laden und Einfügen im Editor und beim Speichern und Rendern auf dem Server verloren (L-01).
- Content-Import: Ein Archiv mit `data/a/b` vor `data/a` (Datei und Ordner gleichen Namens in umgekehrter Reihenfolge) wurde nicht als Kollision erkannt; das Entpacken endete mit einer PHP-Warnung und der Meldung „kein ZIP“. Jetzt lehnt der Import es in beiden Reihenfolgen als „Unzulässiger Eintrag im Archiv“ ab und prüft vor dem Schreiben, ob das Ziel ein Ordner oder Link ist (Audit 4.2 AP-06.5/S7).
- Entra-SSO: Ein Rücksprung mit `?error[]=x` (oder `?hop[]=1`) erzeugte die PHP-Warnung „Array to string conversion“. Fehlercodes werden nur noch als Zeichenkette übernommen, sonst steht `error` (Audit 4.2 NEW-AP20-MASK-2).
- `update-recover.php --rollback` schließt jetzt auch ab, wenn der Rückfall im Updater eine Einstiegsdatei schon aus der Sicherungskopie zurückgeschoben hatte, die neue Datei aber nicht ins Staging zurückverschieben konnte. Bisher meldete das Skript dauerhaft „Einstiegsdatei nicht wiederherstellbar“, und die Website antwortete weiter mit 503. `--status` zeigt den Zustand als „alt, Kopie schon zurückgeschoben“.
- *Diagnose → Assets*: Ein nicht lesbarer Unterordner oder ein verwaister Symlink unter `CMS/assets/` bricht die Seite nicht mehr ab; die Größe zählt dann nur die lesbaren Dateien.
- Formulare: Kamen während eines CSV-Exports Eingänge hinzu oder wurden welche gelöscht, enthielt der Export einzelne Eingänge doppelt oder ließ welche aus (Audit 4.2 AP-12.2).
- Kategorieseiten: Beiträge mit gleichem Datum hatten keine feste Reihenfolge und konnten beim Blättern doppelt erscheinen oder fehlen (Audit 4.2 NEW-01).
- Admin, Menü-Editor: In der Karte „Theme-Positionen“ überdeckte „Bearbeiten“ bei 1.280 px mit erweiterten Textabständen den Positionsnamen; der Button rutscht jetzt unter den Namen. Admin, KI-Übersetzung: Bei 320 px verbreiterte „Übersetzungs-Einstellungen speichern“ die Seite um 4 px; die Umbruchregel für Buttons in Karten gilt jetzt auch auf Admin-Seiten ohne `.page-body` (WCAG 1.4.12).
- Nachtrag zu 4.3.4: Azure-Mail-Token und Entra-Anmeldung: Ein Fehlerobjekt ohne Text (`{"error":{"code":"…"}}`) ergab die PHP-Warnung „Array to string conversion“ und den Fehlertext „Array“. Azure nennt seit 4.3.4 den Fehlercode bzw. „Unbekannter Azure-Fehler“, Entra den Fehlercode `token_error` (Audit 4.2 NEW-AP20-MASK-2).
- Nachtrag zu 4.3.4: Medien: *Bild ersetzen* überschrieb eine WebP-Datei mit einer leeren Datei, wenn das neue Bild mehr als 16.383 Pixel Kantenlänge hatte, und löschte die Sicherung; das alte Bild war verloren. Seit 4.3.4 wird der Ersatz mit „Die neue Bilddatei konnte nicht gespeichert werden.“ abgelehnt, das alte Bild bleibt erhalten (Audit 4.2 NEW-AP06-REPLACE-WEBP).
- Nachtrag zu 4.3.4: Medien: Die WebP-Erzeugung prüft die Pixelgrenze (`CMS_MAX_IMAGE_PIXELS`) vor dem Dekodieren auch für vorhandene Dateien. Verarbeitungsjob, Cron-Nachgenerierung und Medienimport dekodierten übergroße Altbilder bis 4.3.3 vollständig, ein 56-Megapixel-PNG mit rund 600 MB Speicher (Audit 4.2 NEW-AP06-PIXEL-WEBP).

### Sicherheit
- Archive: Update-Pakete, die Wiederherstellung aus einer Sicherung und der Dokumentations-Abgleich von GitHub lehnen doppelte Einträge und Datei/Ordner-Kollisionen jetzt vor dem Entpacken ab, wie seit 4.3.4 der Content-Import. Die Wiederherstellung meldet „Das Archiv enthält doppelte Einträge oder eine Datei und einen Ordner gleichen Namens.“ und bricht vor dem Snapshot ab. Leere Pfadsegmente (`uploads//p.txt`) umgehen die Prüfung nicht; maßgeblich ist der Pfad aus den nicht leeren Segmenten, den auch `extractTo()` schreibt (Audit 4.2 AP-06.5/S7).
- Systemhinweise im Admin-Sidebar-Footer: Die Liste wird für alle Konten gemeinsam zwischengespeichert. Hinweise mit Berechtigung (Community: Meldungen in der Moderations-Warteschlange, `community.moderate`; Zählerneuberechnung, `community.manage`) hingen davon ab, welches Konto den Cache zuerst füllte; Konten ohne die Berechtigung sahen sie danach bis zu fünf Minuten lang. Die Berechtigung wird jetzt mit dem Hinweis gespeichert und bei der Ausgabe für das angemeldete Konto geprüft (Audit 4.3).
- Nachtrag zu 4.3.4: Entra-Anmeldung: Die Beschreibung fehlgeschlagener Anmeldungen im Audit-Log (`sso_login_failed`) maskiert ein von der Gegenstelle zurückgespiegeltes Geheimnis. Bis 4.3.3 entfernte der Zeichenfilter das `=` in `client_secret=…` vor der Maske, sodass das Geheimnis im Klartext stehen blieb (Audit 4.2 NEW-AP20-MASK-1).
- Nachtrag zu 4.3.4: KI: Ein in den Haupttext eingeschleuster Satz konnte über die Anbieter-Antwort `noindex`/`nofollow` vorschlagen lassen, das der Editor ohne Rückfrage übernahm; nach dem normalen Speichern war die Seite aus dem Index. Seit 4.3.4 kommen Robots-Direktiven nicht mehr von der KI (Audit 4.2 AP-19.2–19.4).

**Upgrade-Hinweise**

- Keine Schemaänderung (bleibt v28). Nach dem Einspielen der Dateien wie bei jedem Core-Update `php CMS/cli.php schema:update --backup` ausführen oder *System → Updates → Datenbankschema* öffnen.
- Neue Einstellung `seo_sponsored_add_nofollow` (*SEO → Technisch*, Standard an): Externe Links in als Anzeige gekennzeichneten Beiträgen erhalten neben `sponsored` auch `nofollow`. Bestehende Beiträge sind nicht gekennzeichnet und werden unverändert ausgegeben. `seo_sponsored_link_marker` (Standard aus) und `seo_sitemap_news_exclude_sponsored` (Standard an) sind ebenfalls neu. Sitemaps, die vor dem Update gespeichert wurden, enthalten gekennzeichnete Beiträge in `news.xml`, bis das Bundle neu erzeugt wird (Speichern unter *SEO → Sitemap* oder `php CMS/cli.php sitemap:regenerate`).
- Theme cms-default: Unter `/en/` erscheinen die bisher deutschen Standardtexte jetzt englisch. Eigene Texte aus dem Customizer bleiben in allen Sprachen unverändert. Eigene Übersetzungen der neuen Schlüssel `theme.*` gehören nach `CMS/lang/<sprache>.yaml`; abgeleitete Themes, die `meridian_t()` überschreiben, übernehmen den optionalen dritten Parameter `?string $locale = null`. Eigene Themes zeigen ohne Anpassung kein Anzeige-Badge; sie rufen `cms_post_sponsored_badge()` auf (`rel`, JSON-LD, RSS und Sitemap wirken unabhängig vom Theme).
- Systemhinweise (`AdminNoticeService`): Der Cache-Schlüssel heißt jetzt `admin_system_notices_v2`, der alte Eintrag läuft nach höchstens fünf Minuten ab. Eigene Prüfungen, die Hinweise nur für bestimmte Konten liefern, geben die Berechtigung als drittes Argument an (`AdminNoticeService::registerCheck('name', $pruefung, 'capability')` oder je Hinweis `makeNotice(..., 'capability')`); eine Rechteabfrage innerhalb der Prüfung wirkt wegen des gemeinsamen Caches nicht zuverlässig.
- Konsole: Gibt es Arbeitsverzeichnisse abgebrochener Updates, die älter als 6 Stunden sind, enthält `status` eine Warnung, und `status --exit-on=warning` endet mit Exit 1. Das nächste Update räumt Staging-Reste auf; Rollback-Verzeichnisse (`365cms_upd_backup_*`) mit Inhalt prüfen und danach löschen.
- Archive: Von Hand gebaute Update-Pakete oder Sicherungen mit doppelten Namen oder einem Namen, der zugleich Datei und Ordner ist, neu packen. Vom CMS erzeugte Sicherungen und offizielle Pakete sind nicht betroffen; doppelte Ordnereinträge (`ordner/`) bleiben erlaubt.
- Editor: Plugins oder Themes, die `window.Hyperlink` oder das Inline-Werkzeug `hyperlink` in eigenen Editor-Konfigurationen verwenden, auf `cmsLink` (`window.CmsLinkInlineTool`) umstellen. Das Update-Paket entfernt `CMS/assets/editorjs/hyperlink.umd.js` nicht zwingend; die Datei wird nicht mehr geladen und kann gelöscht werden. Nach dem Update im Admin einmal neu laden (Browser-Cache). `rel`-Werte wie `sponsored` oder `ugc`, die der Editor vor 4.3.5 in Tabellen oder Listen der Wissensdatenbank verworfen hat, bei Bedarf über das Panel neu setzen.
- Kategorieseiten: Beiträge mit gleichem Datum stehen jetzt nach ID absteigend. Eigene Themes mit dem Template `category` erhalten dieselben Variablen wie bisher. Plugins, die `FormSubmissionService::list()` aufrufen, erhalten `form_title` und `form_key` wie bisher; der Filter `before` ist intern für den Export gedacht.
- Hängt eine Installation nach einem abgebrochenen Core-Update mit „Einstiegsdatei nicht wiederherstellbar“ fest: die neue `CMS/update-recover.php` von Hand ins CMS-Verzeichnis kopieren (das Journal blockiert jedes Update) und `php CMS/update-recover.php --rollback` erneut ausführen.
- Wer von Hand aktualisiert: Pakete und Prüfsummen liegen unter `RELEASE/PUBLIC/` (`core/365cms/` und `SHA256SUMS`); prüfen mit `cd RELEASE/PUBLIC && sha256sum -c --ignore-missing SHA256SUMS`. Eigene nginx-Konfigurationen sperren `update-recover.php` wie `cli.php` (seit 4.3.4).
- Nachtrag zu 4.3.4: Theme cms-default zeigt Zähler wie Aufrufe und Trefferzahlen auf deutschen Seiten mit Tausenderpunkt („12.345“, bis 4.3.3 „12,345“). Wer das alte Format braucht, definiert `meridian_number()` in einem Child-Theme oder Plugin vor dem Laden des Themes (mit `function_exists` geschützt); dasselbe gilt für `meridian_format_date()`.
- Nachtrag zu 4.3.4: Admin bei schmalen Fenstern: Aktionsbuttons im Seitenkopf rutschen unter den Titel, Buttons in Karten brechen unter 576 px um. Auf breiten Fenstern ändert sich nichts.

**Bekannte offene Punkte**

- Kategoriearchiv auf MySQL 8.0 ab rund 25.000 Beiträgen: Die Zählung beginnt mit `idx_expires` über alle veröffentlichten Beiträge statt mit der Kategorie (Suite `core-performance` bei Faktor 5, vier Fehler für `/kategorie/kategorie-3`, schon vor 4.3.5 vorhanden). Auf MariaDB tritt das nicht auf; Kategorie-Feed und Admin-Beitragsliste sind auf beiden Datenbanken grün. Der Kategoriefilter im Redaktionskalender (`EditorialCalendarService`) nutzt noch „`category_id = ?` OR EXISTS …“.
- Leistung: Medienordner ohne Seitenaufteilung (bei 4.160 Dateien 41 MB HTML, braucht eine Entscheidung zur Oberfläche), Suchen unter Last (`LIKE` über alle Zeilen) und ein Lauf hinter nginx/PHP-FPM mit produktivem Pufferpool stehen aus; die Zeiten des Lasttests stammen vom eingebauten PHP-Server.
- Kennzeichnung „Anzeige“ gilt nur für Beiträge (Dienst für Seiten vorbereitet, ohne Oberfläche). Die Einstellungen nur in der Datenbank zu ändern verwirft das gespeicherte Sitemap-Bundle nicht.
- Link-Eigenschaften: Keine Stichprobe mit Bildschirmlesern (NVDA, VoiceOver), wie auch für 42X-04 und AP-14.3. Der Hinweis „Link-Eigenschaften (Strg+K)“ kann die Zeile unter dem Link verdecken, solange der Cursor im Link steht. Buttons mit absoluter Adresse der eigenen Website öffnen wie bisher in neuem Tab.
- Nach einem halb abgeschlossenen Rückfall im Updater ist die neue Fassung der betroffenen Einstiegsdatei verloren; `update-recover.php --forward` lässt dann die alte stehen. Empfohlen bleibt `--rollback` und danach ein erneutes Update.
- Keine automatische Versions- und Advisory-Überwachung der Bibliotheken unter `CMS/assets/` mehr (kein CI-Workflow, kein Dependabot); der byte-gleiche Neubau des CommonMark-Bündels ist nicht mehr prüfbar. Eine neue CI muss für `schema-upgrade` den Paket-Commit `13e75978` und die Tags `V4.0.0`/`V4.2.0` holen.
- Werte, die Plugins selbst mit `CryptoService` verschlüsseln, werden beim Schlüsselwechsel weder gezählt noch umgeschlüsselt.
- Bewusst offen, weil ein Mensch, ein Zugang oder ein Schlüssel des Betreibers nötig ist: Ed25519-Schlüssel des Betreibers (42X-06, Pakete weiter unsigniert), Abgleich der CodeQL-Alarme in der GitHub-Ansicht (AP-15), Theme-Patch im externen Theme (42X-01).

## [4.3.4] - 2026-12-27

Restpunkte aus dem Audit von 4.2.0, Aktualisierung und Bereinigung der mitgelieferten Bibliotheken; alle liegen jetzt unter `CMS/assets/`. Schema unverändert v28.

### Hinzugefügt
- `CMS/update-recover.php` (nur Konsole): setzt einen abgebrochenen Core-Tausch mit `--status`, `--rollback` oder `--forward` fort. Der Tausch führt dafür ein Journal; solange es liegt, antworten Web, Cron und Konsole mit 503 bzw. Exit 75.
- Sicherheits-Audit: Prüfung „Gespeicherte Geheimnisse und Schlüsselring“.
- Konstante `CMS_PAYMENT_WEBHOOK_SLOTS` (Standard 4) begrenzt gleichzeitige Mollie-Webhooks.

### Geändert
- PHP-Bibliotheken: `symfony/mailer`, `mime`, `translation`, `yaml` 8.2.2; `symfony/event-dispatcher` 8.2.1; `symfony/clock` 8.2.0; `symfony/contracts` 3.8.1; `symfony/polyfill-mbstring` 1.44.1; `nesbot/carbon` 3.17.0; `league/commonmark` 2.11.5 mit `nette/utils` 4.1.7; `masterminds/html5` 2.13.0 (Dompdf); `directorytree/ldaprecord` 4.1.4; `firebase/php-jwt` 7.3.1; `melbahja/seo` 3.1.0; `poliander/cron` 3.4.0; `teamtnt/tntsearch` 5.4.0; `ezyang/htmlpurifier` 4.19.1; `egulias/email-validator` 4.0.5. Lokale Anpassungen bleiben erhalten.
- JavaScript/CSS: Tabler 1.8.6, Tabler Icons 3.62.0 (Schrift jetzt in Teildateien je Kategorie), DOMPurify 3.5.2, Editor.js `header` 2.8.9, `paragraph` 2.11.10, `table` 2.4.6.
- Community: `ContentRenderer::VERSION` 2 wegen des neuen CommonMark-Bündels.
- Bibliotheksdokumentation und Drittanbieter-Hinweise auf die neuen Stände gebracht.
- Webhooks: Empfänger ohne Fehlschläge werden zuerst bedient, das Zeitbudget des Laufs wird eingehalten, 30 Tage offene Zustellungen werden aufgegeben.
- Zahlungen: Mollie wird im Webhook mit 8 s abgefragt; bei Störung oder ohne freien Platz antwortet der Webhook mit 503.
- Löschfristen: `retention:run` kennt alle Regeln der Seite Löschfristen.
- Theme `cms-default`: Datum, Zahlen und Bedientexte folgen der Sprache der Seite.
- KI: keine Robots-Vorschläge mehr; übersetzter Titel und Kurzfassung sind reiner Text.
- *Diagnose → Assets* zeigt nur noch eine Tabelle der mitgelieferten Bibliotheken (ohne Schriften, CSS und JS des CMS) und der eigenen Editor.js-Module: Zweck, Verwendung, Version, Upstream-Stand, Lizenz, Pfad, Größe, PHP-Ladeprüfung und Links, mit Suche, Kategoriefilter und Badges für eigene und angepasste Einträge.

### Entfernt
- Ungenutzte Pakete: `symfony/ai-platform` und die nur dafür mitgelieferten `symfony/serializer`, `property-info`, `property-access`, `type-info`, `uid`, `string`, `polyfill-uuid`, `polyfill-intl-grapheme`, `oskarstark/enum-helper`, die drei `phpdocumentor`-Pakete, `phpstan/phpdoc-parser`, `webmozart/assert` und `doctrine/deprecations`. Plugins, die diese Klassen nutzen, müssen sie selbst mitbringen.
- Verzeichnis `CMS/vendor/`: Dompdf und seine vier Abhängigkeiten liegen unter `CMS/assets/` und laden über den zentralen Autoloader; `vendor/dompdf/autoload.php` gibt es nicht mehr.
- Dateien unter `CMS/assets/`, die nichts lädt (unter anderem `css/main.css`, `css/admin-sidebar.css` und mehrere Logo-Varianten).
- Der ungenutzte Weg für den Plugin-ZIP-Upload (`PluginManager::installPlugin()` lehnt jeden Aufruf ab).

### Behoben
- Nach einem Schlüsselwechsel oder einer Wiederherstellung werden gespeicherte Geheimnisse, auch die der Webhooks, auf den aktuellen Schlüssel gebracht.
- Abgebrochene Plugin- und Theme-Updates hinterlassen keine Reste mehr, fehlende Ordner werden zurückgeschoben.
- Standard-Admin und Installer: keine Zugangsdatei ohne angelegtes Konto, gleichzeitige Aufrufe legen kein zweites Konto an.
- Tabellen reparieren und optimieren läuft nur unter der Sperre `schema`.
- CSV-Importe: Zeichensätze, Dubletten und wiederholter Import; Weiterleitungen mit Umlauten.
- Feeds: RSS 1.0, fehlerhafte Feeds, internationale Adressen, keine Dubletten ohne `guid`.
- Medien: keine leeren WebP-Dateien ab 16384 px; leere Dateien werden mit `Content-Length: 0` ausgeliefert.
- Community: Löschungen durch die Moderation stehen im Moderationsprotokoll; Rollen- und SSO-Hooks sind gegen werfende Plugins abgesichert.
- Editor: Enter in der Bildunterschrift eines Embeds legt einen Absatz an.
- Barrierefreiheit: Reiter der Rechtstexte, Textabstände im Mitgliederbereich und im Admin.

### Sicherheit
- `symfony/mime` und `mailer`: unter anderem SMTP-Kommando-Einschleusung über nackte Zeilenumbrüche (CVE-2026-149610), Versand an eine andere Domain (CVE-2026-149607) und mehrere Dienstblockaden.
- `league/commonmark`: Dienstblockaden durch präpariertes Markdown (u. a. CVE-2026-149507, CVE-2026-147646).
- `masterminds/html5`: Attribute mit Seitenvorschub-Zeichen konnten beim Parsen gefährlich werden; quadratische Laufzeit.
- `nesbot/carbon`: quadratische Laufzeit beim Parsen langer Datums- und Dauerangaben.
- Fehlertexte von Gegenstellen werden vor dem Speichern maskiert.
- Editor: eingefügtes Fremd-HTML wird in einem inerten Dokument ausgewertet.
- Entpacken von Archiven lehnt doppelte Einträge und Kollisionen ab.

## [4.3.3] - 2026-12-27

### Hinzugefügt
- Alarme: Offene Alarme lassen sich von Hand entwarnen, mit der Schaltfläche „Entwarnen“ auf *Monitoring → Alarme* (Recht `manage_alerts`, mit Rückfrage) und mit `php cli.php alerts:resolve <schlüssel>` bzw. `alerts:resolve --source=plugin:<slug>` (höchstens 500 je Lauf). Entwarnen bestätigt den Alarm zugleich. War in dieser Phase schon eine Mail zu einem `error`- oder `critical`-Alarm zugestellt, geht wie bei der automatischen Entwarnung eine Entwarnungsmail mit dem Text „Von Hand entwarnt …“ hinaus (abschaltbar über `alerts.send_resolved`). Der Zustand wird nicht geprüft: Besteht er weiter, meldet ihn die Quelle als neuen Alarm. Audit `alerts.resolved_manually`, auf der Konsole zusätzlich `cli.alerts:resolve` (Audit 4.3 ALERT-05).
- Alarm `ops.lock_overdue:<name>` (warning): Hält ein Lauf eine Sperre deutlich länger als vorgesehen (Standard: das Doppelte), meldet das der stündliche Prüfer bzw. `alerts:check`, mit Name, Quelle, PID, Host und Startzeit. Die Grenze steht unter *Monitoring → Alarme* (*Sperre überfällig ab*, Option `alerts.lock_overdue_percent`, 0 = aus). Entwarnung, sobald die Sperre frei ist; gebrochen wird eine Sperre nie (Audit 4.3 OPS-07).
- Konsole: `user:unlock --ldap=<name|DN>` hebt die Sperre einer ersten Anmeldung mit Firmenkonto auf, auch wenn dafür noch kein lokales Konto existiert. Die Ausgabe meldet, ob das Verzeichnis den Namen kennt (`data.ldap_directory`), wie viele Fehlversuche gelöscht wurden und ob Zeilen der Sperre je IP bleiben (aufheben mit `--ip`). Ohne PHP-Erweiterung `ldap` auf dem Konsolenrechner den DN angeben (Audit 4.3 REST-05).
- Konsole: `user:mfa-reset --keep-passkeys` behält die Passkeys des Kontos; verbleibende Passkeys nennt der Befehl dann als Warnung (Audit 4.3 CLI-05).
- LDAP: Konstante `LDAP_UID_ATTRIBUTE` (Standard `auto` = `objectGUID`, sonst `entryUUID`; ein eigener Attributname wie `nsUniqueId`; `none` schaltet die Zuordnung über die Verzeichniskennung ab) (Audit 4.3 REST-03b).
- Community: Nach einem Update von einer Version vor 4.3.0 weist das CMS darauf hin, die Community-Zähler neu zu berechnen: als Warnung in `php cli.php status` (`data.community_recount`), als Systemhinweis „Community-Zähler neu berechnen“ (geprüft mit `community.manage`; die Systemhinweise liegen bis zu 5 Minuten für alle Konten im Cache) und unter *Community → Übersicht* mit dem Knopf „Hinweis ausblenden“. Ein vollständiger `community:recount` (ohne `--dry-run` und `--forum`) beendet den Hinweis. `CMS_COMMUNITY_RECOUNT_HINT = false` schaltet ihn ab (Audit 4.3 F7-8).
- Backup & Restore und Sicherheits-Audit melden Arbeitsverzeichnisse einer abgebrochenen Datei-Wiederherstellung, die noch im CMS-Verzeichnis liegen (Audit 4.3 F7-4).
- Neue Konstanten `CMS_CLI_STRAY_OUTPUT`, `CMS_LOCK_ALLOW_WORLD_WRITABLE` und `CMS_SCHEMA_BOOTSTRAP_LOCK` als Notausgang zu den Verhaltensänderungen unten.
- Plugins melden eigene Sperrnamen mit `JobLock::registerName()` an, damit die Aufbewahrung deren alte Sperrdateien mit aufräumt (Audit 4.3 OPS-13).
- Tests: `search:reindex` setzt einen mit `--max-seconds` beendeten Lauf beim nächsten Aufruf fort, und `webhooks:deliver` neben einem gleichzeitigen `cron:run` sendet keine Zustellung doppelt. Beides ist jetzt mit echten Prozessen gegen MariaDB geprüft und in der Doku beschrieben.

### Geändert
- Konsole: `user:mfa-reset` entfernt standardmäßig alle Passkeys des Kontos, auch ohne TOTP (Audit `passkeys_revoked`, `data.passkeys_revoked`), denn ohne TOTP meldet ein Passkey allein an. Wer nur TOTP zurücksetzen will, gibt `--keep-passkeys` an. `--keep-passkeys` zusammen mit `--revoke-passkeys` endet mit Exit 2 (`invalid_option`) (Audit 4.3 CLI-05).
- Alarme: Der Prüfer `schema.pending` bewertet den Datenbankstand wie `status`, `schema:status` und die Vorprüfung. Er meldet nach einer Stunde auch eine gespeicherte Installationsversion hinter dem Code bei aktuellem Schema (jedes Core-Update ohne Schemaänderung, bis das Datenbank-Update gelaufen ist), ein unvollständiges Schema und eine Datenbank, die neuer ist als der Core (Titel „Datenbank neuer als der Code“). Bisher entwarnte er in diesen Fällen (Audit 4.3 CLI-06).
- Konsole: Ausgaben, die Plugins am Ausgaberahmen vorbei erzeugen (`echo`, `print`, angezeigte PHP-Warnungen), gelangen nicht mehr auf STDOUT. Mit `--json` erscheinen sie als Warnung und gekürzt und redigiert in `data.captured_output`, im Textmodus als „Warnung: Unerwartete Ausgabe abgefangen …“ auf STDERR, mit `--quiet` nur im Log-Kanal `cli`. `CMS_CLI_STRAY_OUTPUT = 'passthrough'` stellt für Text- und Quiet-Modus das Verhalten bis 4.3.2 her (Audit 4.3 F7-3).
- LDAP-Anmeldung: Konten werden über die unveränderliche Verzeichniskennung (`objectGUID` bei Active Directory, `entryUUID` bei OpenLDAP, gespeichert als `user_meta.ldap_guid`) zugeordnet, erst danach über DN und E-Mail-Adresse. Nach einer Umbenennung oder Verschiebung im Verzeichnis meldet sich die Person weiter mit ihrem bisherigen Konto an, der gespeicherte DN wird nachgeführt. Bestehende Konten erhalten die Kennung bei der nächsten Anmeldung oder Synchronisierung (Audit 4.3 REST-03b).
- WordPress-Import (cms-importer 3.2.2): Jeder Beitrag, jede Seite, Tabelle, Weiterleitung und jeder Kommentar wird zusammen mit Schlagwörtern, SEO-Metadaten und Import-Zuordnung in einer Transaktion gespeichert. Lässt sich die Zuordnung nicht speichern, wird der Eintrag zurückgenommen und als Fehler gezählt statt als importiert (Audit 4.3 REST-06 B).
- Bestellungen: Wird eine Bestellung im Backend von Hand auf „bezahlt“ gesetzt, wird die Zahlungszeit (`paid_at`) einmalig festgehalten (Audit 4.3 F7-7).
- Die Löschfrist `lock_files` entfernt nur noch erkennbare Sperrdateien von 365CMS. Andere fällige `*.lock`-Dateien im Sperrverzeichnis bleiben liegen und werden bei einem echten Lauf im Log-Kanal `retention` gemeldet (Audit 4.3 OPS-13).
- `php CMS/update.php` auf der Konsole prüft beim Lauf die Vorprüfung `schema` wie `cli.php schema:update` (Exit 3, Exit 75 bei laufendem Core-Update). Hinweise stehen auf STDERR, das JSON auf STDOUT bleibt wie bisher (Audit 4.3 OPS-10).
- Die automatische Migration beim ersten Aufruf nach einem Update und die Aktionen *Fehlende Tabellen erstellen* und *Tabellen reparieren* unter *System → Diagnose (Datenbank)* laufen unter der Sperre `schema`. Läuft gerade ein Datenbank-Update oder eine Wiederherstellung, überspringt der Aufruf die Migration (ein späterer holt sie nach), bzw. die Aktion meldet „läuft bereits“. `CMS_SCHEMA_BOOTSTRAP_LOCK = false` schaltet das für die automatische Migration ab (Audit 4.3 F7-2).
- Alarme (Entwickler): `AlertService::resolve()` liefert `true`, wenn der Aufruf entwarnt hat; `resolveSource()` zählt nur noch tatsächlich entwarnte Alarme. Neu: `resolveManually()`, `resolveSourceManually()`, `openKeys()`, `RunResult::withExtra()`, `DatabaseUpdateRunner::updateState()`, `JobLock::heldLocks()`.

### Veraltet
- Konsole: `user:mfa-reset --revoke-passkeys` ist ohne Wirkung (Passkeys werden standardmäßig entfernt) und bleibt in 4.x erlaubt.

### Behoben
- Wiederherstellung und Datenbank-Update konnten gleichzeitig laufen. Die Wiederherstellung (Admin, `backup:restore`, Rückfall unter *Performance*) nimmt jetzt auch die Sperre `schema`; während eines Datenbank-Updates beginnt sie nicht (`backup:restore`: Exit 75, Wartungsmodus unberührt). Ein Datenbank-Update während einer Wiederherstellung meldet „Eine Wiederherstellung läuft bereits seit …“ (Exit 75) (Audit 4.3 F7-1).
- Zahlungen: Wurden zwei offene Bestellungen desselben Pakets in umgekehrter Reihenfolge bezahlt, beendete die Erstattung der früher bezahlten Bestellung das Abo, während die der zuletzt bezahlten es weiterlaufen ließ. Maßgeblich ist jetzt der Zahlungszeitpunkt (`paid_at`, ersatzweise `created_at`, bei Gleichstand die größere ID). Auch die Vorlage für Folgebestellungen ist die zuletzt bezahlte Bestellung (Audit 4.3 F7-7).
- WordPress-Import: Brach ein Schritt zwischen dem Anlegen eines Inhalts und dem Speichern seiner Zuordnung ab, entstand beim Fortsetzen eine Kopie mit Slug-Zusatz; ein Kommentar ohne Zuordnung wurde beim nächsten Import doppelt angelegt (Audit 4.3 REST-06 B).
- Plugins: Alarme, die bis 4.3.1 beim automatischen Deaktivieren eines Plugins offen geblieben sind, ließen sich nur bestätigen; die Zeile blieb offen, zählte gegen die Obergrenze von `alert_state` und wurde nie gelöscht. „Entwarnen“ bzw. `alerts:resolve --source=plugin:<slug>` schließt sie jetzt (Audit 4.3 ALERT-05).
- Konsole: Gab ein Plugin beim Laden oder in einem Plugin-Befehl etwas mit `echo` aus, stand das mit `--json` vor dem JSON-Objekt, und STDOUT war kein gültiges JSON mehr (Audit 4.3 F7-3).
- Konsole: `user:mfa-reset` änderte bei einem Konto mit Passkeys, aber ohne TOTP nichts, obwohl gerade der verlorene Passkey der Notfall ist (Audit 4.3 CLI-05).
- Ist die Sperrdatei nicht anlegbar, nennt die Meldung die tatsächliche Ursache und nie `chmod 777`. Das gilt jetzt auch für `queue:run`, `community:recount` und den WXR-Import, die vorher mit einem unbehandelten Fehler endeten (Audit 4.3 OPS-01).
- Datei-Wiederherstellung: Lässt sich das Archiv nicht entpacken, bleiben keine Arbeitsverzeichnisse im CMS-Verzeichnis zurück. Reste abgebrochener Läufe räumt die nächste Sicherung oder Wiederherstellung auf (Staging nach 6 Stunden). Ein Rückfall-Verzeichnis, das noch `uploads/`, `themes/` oder `plugins/` enthält oder nicht lesbar ist, wird nie gelöscht, auch nicht nach einem gescheiterten Zurückverschieben; das CMS sperrt und meldet es (Audit 4.3 F7-4).

### Sicherheit
- Datei-Wiederherstellung: Staging- und Rückfall-Verzeichnis heißen jetzt `.365cms_restore_stage_*` bzw. `.365cms_restore_rollback_*`, haben die Rechte 0700 und enthalten ab dem Anlegen eine `.htaccess`, die jeden Zugriff verweigert. Bis 4.3.2 waren sie während eines Restores ohne Sperrregel abrufbar (Apache und nginx), einschließlich privater Mitglieder-Uploads. `.htaccess` und das nginx-Beispiel sperren `^/\.?365cms_restore_` (Audit 4.3 F7-4).
- Aufgaben mit Sperre (Cron, Mail-Versand, Sicherung, Wiederherstellung, Datenbank-Update, Installation von Core-, Plugin- und Theme-Updates, Tabellenreparatur unter *System → Diagnose (Datenbank)*, Aufbewahrung, Import, `community:recount`) legen in einem Sperrverzeichnis, das für alle beschreibbar ist, keine Sperrdateien mehr an und brechen mit Ursache und Abhilfe (`chmod o-w`) ab. Gehört das Verzeichnis dem PHP-Benutzer und hat es kein Sticky-Bit, entzieht 365CMS das Schreibrecht für alle selbst. `php CMS/cli.php check` meldet es als blockiert (`lock_dir_insecure`) (Audit 4.3 OPS-01).
- `php CMS/update.php` startet auf der Konsole nicht mehr als root (Exit 4; `--allow-root` übergeht die Sperre). Die Prüfung läuft, bevor die Datenbank geöffnet wird (Audit 4.3 OPS-10).
- LDAP: Ein im Verzeichnis neu vergebener DN (etwa nach Austritt und Wiedereintritt unter demselben Namen) wird nicht mehr dem lokalen Konto der früheren Person zugeordnet, sobald dieses Konto seine Verzeichniskennung gespeichert hat (Anmeldung oder LDAP-Erstsynchronisierung ab 4.3.3) und der neue Eintrag eine Kennung trägt. Konten ohne gespeicherte Kennung, etwa von Personen, deren Eintrag schon vor dem Update gelöscht wurde, ordnet das CMS weiter über den DN zu. Hat der neue Eintrag eine andere Adresse, erhält die neue Person ein eigenes Konto und der veraltete DN wird vom alten Konto gelöst; trägt er dieselbe Adresse wie das alte Konto, wird die Anmeldung abgewiesen („nicht zugeordnet“). Das Log vermerkt den Vorgang (Audit 4.3 REST-03b).
- `user:unlock --ldap=<DN>` erkennt einen DN auch mit maskierten Trennzeichen im Wert (`CN=Muster\, Lena`) und mit Leerzeichen um trennende Kommas (Audit 4.3 REST-05).

## [4.3.2] - 2026-12-22

### Hinzugefügt
- LDAP: Sperre je Firmenkonto. Nach 3 Fehlversuchen mit demselben Verzeichniskonto in einer Kette von je höchstens 30 Minuten bindet die Anmeldung mit Firmenkonto dieses Konto vorübergehend nicht mehr, auch nicht mit dem richtigen Passwort. Die Sperre gilt unabhängig von IP-Adresse, Sitzung und Schreibweise des Namens. So kann der CMS-Login das Konto im Active Directory nicht mehr sperren. Abgewiesene Versuche zählen weiter im IP-Limit `login`. Einstellbar über `LDAP_LOCKOUT_THRESHOLD` (0 = aus, höchstens 10, Standard 3) und `LDAP_LOCKOUT_WINDOW` (60 bis 7200 Sekunden, Standard 1800). `user:unlock` hebt die Sperre für Verzeichniskonten mit lokalem Konto auf, Audit-Grund `locked`.
- Konsole: `user:unlock --ip=<adresse>` entfernt zusätzlich die Anmeldeversuche mit diesem Konto, die in die Sperre je IP zählen, aber nur von dieser Adresse.
- Konsole: `user:mfa-reset` kennt `--revoke-passkeys` (entfernt alle Passkeys des Kontos, Audit `passkeys_revoked`) und `--end-sessions` (beendet alle Sitzungen und API-Tokens). Ohne Schalter nennt der Befehl verbleibende Passkeys in `data.passkeys` und als Warnung, denn ohne TOTP meldet ein Passkey allein an.
- Konsole: `check` prüft das Sperrverzeichnis. Es meldet fehlendes Gruppenschreibrecht, ein für alle beschreibbares Verzeichnis und Sperrdateien in fremder Gruppe oder ohne Schreibrecht (`lock_permissions`), überfällige Sperren (`lock_overdue`) und ein Sperrverzeichnis auf NFS oder SMB (`lock_on_network_fs`). Es nennt die Besitzer von `cache/`, `uploads/` und dem Sicherungsverzeichnis. Ein nicht anlegbares oder nicht beschreibbares Sperrverzeichnis blockiert (`lock_dir_unusable`, Exit 3).
- Konsole: `status` zeigt, wie der letzte OPcache-Reset im Webserver ausging (`opcache_reset_last`). Lehnt PHP den Reset ab (`opcache.restrict_api`), warnt `status`.
- Datenaufbewahrung: Neue Regel `lock_files` entfernt freie Sperrdateien, die 30 Tage unbenutzt sind (etwa `cms-importer-<id>.lock`). Gehaltene Sperren bleiben.

### Geändert
- Alarme: Ein Viertel des Mail-Budgets (`alerts.max_mails_per_hour`, abgerundet) bleibt Mails zu `critical`-Alarmen vorbehalten (neu, eskaliert oder wiederholt). Bisher konnte eine Flut von Warnungen das Budget aufbrauchen, und die Mail eines kritischen Alarms fiel aus. Beim Standard von 20 Mails je Stunde gehen für `warning`, `error` und Entwarnungen höchstens 15 Mails hinaus. Über dem Budget verworfene Mails werden wie bisher nicht nachgeholt; Admin-Hinweis und Webhook stellen weiter zu.
- Alarme: Hält `alert_state` 1 000 Zeilen, nimmt die Alarmierung keine neuen Schlüssel von Plugins (`plugin:*`) mehr an (Log-Grund `state_full`, Audit `alerts.state_full` höchstens einmal je Stunde). Vorhandene Schlüssel und Core-Alarme laufen weiter.
- Monitoring → Alarme: Das Formular „E-Mail und Schwellen“ verlangt wie die übrigen Änderungen der Seite das Recht `manage_alerts`. Für die Rolle `admin` ändert sich nichts.
- Konsole: `status` bewertet das Schema wie `schema:status`. Ein offener Versionsstand und ein Core-Downgrade bei gleichem Schema sind Fehler der Ampel. `data.schema` enthält zusätzlich `downgrade`; `data.schema.update_required` ist jetzt auch bei offenem Versionsstand `true` und bei einem erkannten Downgrade immer `false`. Nach dem Tausch der Dateien zeigt `status --exit-on=error` deshalb Rot, bis `schema:update` gelaufen ist.
- Wiederherstellung: Der Rollback-Snapshot vor einer Wiederherstellung trägt im Manifest `rollback_for` und löst `cms_backup_created` nicht mehr aus. Er wird weder sofort noch beim täglichen Nachholen offsite kopiert und verdrängt so kein gutes Offsite-Backup mehr. „Jetzt offsite kopieren“ bleibt möglich.
- Sperrdateien: Neue Sperrdateien bekommen die Rechte 0660 statt 0664; bestehende zieht ihr Besitzer bei der nächsten Nutzung nach.
- Konsole: Sperrt eine Zeile der Vorprüfung wegen eines laufenden Core-Updates, endet der Befehl mit Exit 75 (`update_in_progress`) statt 3, auch wenn weitere Zeilen sperren.
- Konsole: `update:check` erwartet von der Update-Quelle eine Version der Form `x.y.z` (optional mit Zusatz `-…` oder `+…`; ein vorangestelltes `v` oder `V` fällt weg). Meldet die Quelle ein Update mit ungültiger Version, endet der Befehl mit `update_version_invalid` (Exit 1); ohne verfügbares Update bleibt `latest_version` leer, und es gibt nur eine Warnung.
- Updates: Die Update-Prüfung über GitHub erkennt Tags mit großem `V` (etwa `V4.3.2`) und meldet solche Updates wieder.
- Konsole: Plugin-Befehle mit unbekanntem oder werfendem `preflightProfile()` werden bei der Anmeldung verworfen. Wirft `auditMetadata()`, entsteht der Audit-Eintrag trotzdem (`audit_metadata_failed`).
- LDAP: Ein unbekannter Name löst dieselben Verzeichnisanfragen aus wie ein falsches Passwort (Ausgleichs-Bind auf `cn=365cms-timing-dummy,<LDAP_BASE_DN>`). Vorhandene Namen sind nicht mehr an der Antwortzeit erkennbar.
- cms-importer 3.2.1: Ein abgebrochener Import ohne „Duplikate überspringen“ legt beim Fortsetzen bereits angelegte Beiträge, Seiten und Tabellen nicht noch einmal an („Bereits in diesem Import angelegt“).

### Entfernt
- Der ungenutzte elFinder-Connector `CMS\Services\ElfinderService` ist nicht mehr im Core. Er hatte keine Zugriffs-, CSRF- und Upload-Prüfung; im Core und in den mitgelieferten Plugins gab es keine Nutzung.

### Behoben
- Alarme: Ersetzte der Redactor in einem Titel nahe 150 Zeichen etwas (etwa eine E-Mail-Adresse), wurde der Titel länger als die Spalte. Unter striktem `sql_mode` gingen dann Wiederholungen, Eskalationen und neue Phasen verloren, und eine Eskalation galt als zugestellt. Titel und Text werden jetzt nach der Redaktion auf 150 bzw. 2 000 Zeichen gekürzt.
- Alarme: Schaltete die sofortige Webhook-Zustellung eines `critical`-Alarms einen Empfänger ab, ging der Alarm `webhook.endpoint_disabled:<id>` verloren. Die sofortige Zustellung läuft jetzt erst nach dem Alarm.
- Monitoring → Alarme: Die Security-Alarmierung zeigte bei mehreren Empfängern „Inaktiv“, obwohl die Mails an alle Adressen gingen.
- Plugins: Deaktivierte das CMS ein Plugin beim Laden selbst (Startdatei fehlt oder wirft), blieben dessen offene Alarme stehen. Sie werden jetzt entwarnt. Alarme, die bis 4.3.1 so offen geblieben sind, beendet „Bestätigen“ oder `alerts:ack <schlüssel>`.
- Konsole: `backup:restore` schaltete bei belegter Sperre `backup` kurz den Wartungsmodus ein und wieder aus, mit `--keep-maintenance` blieb er sogar an. Der Befehl erkennt die Sperre jetzt vorher und endet mit Exit 75.
- Konsole: `backup:create --offsite` endete bei belegter Sperre `backup` nach der lokalen Sicherung mit Exit 1 (`offsite_failed`) statt 75 (`lock_active`).
- Datenaufbewahrung: Eine nicht anlegbare Sperrdatei meldete „läuft bereits“ (Exit 75), und Automatisierungen wiederholten endlos. Jetzt Exit 1 (`lock_unavailable`) mit eigener Meldung.
- Konsole: `--user=<zahl>` suchte nur die Konto-ID und traf so bei einem numerischen Benutzernamen still ein anderes Konto, auch bei `user:mfa-reset`. Eine Zahl sucht jetzt ID und Benutzernamen; passt sie auf zwei Konten, endet der Befehl mit Exit 2 (`ambiguous_user`).
- Konsole: `php CMS/update.php` hob während eines Core-Updates oder einer Wiederherstellung das Schema an. Es prüft jetzt vor jedem Datenbankzugriff die Update-Sperre (Exit 75, im Web 503).
- Konsole: `cli.php` endete unter einem falschen PHP-Binary (etwa `php-cgi` im Cron) stumm mit Exit 0. Jetzt mit Meldung auf STDERR und Exit 1.
- Konsole: Nach Strg+C während der Passworteingabe blieb das Terminal ohne Echo. Die Konsole stellt den Terminalzustand jetzt immer wieder her (`input_aborted`). Lässt sich das Echo im Terminal nicht abschalten (kein `stty`, `proc_open` gesperrt, Windows), liest sie kein Passwort und endet mit `echo_unavailable` (Exit 2); dann das Passwort per Umleitung an `--password-stdin` übergeben.
- Konsole: Ob der Webserver einen mit `cache:opcache-reset` angeforderten Reset ausgeführt hatte, war nicht zu sehen. Der nächste Web-Aufruf hält das Ergebnis jetzt fest; `status` zeigt es (`opcache_reset_last`) und warnt, wenn PHP den Reset ablehnt (`refused`, etwa wegen `opcache.restrict_api`). Fehlt OPcache im Webserver oder ist es aus, gilt das nicht als Fehler. Der Befehl selbst meldet weiterhin nur, dass der Reset vorgemerkt ist.
- Konsole: Wirft eine Einzelprüfung der Vorprüfung, steht die Ursache jetzt im Log-Kanal `preflight`, auf den die Meldung verweist.
- LDAP: War der Verzeichnisname lokal schon vergeben, brach die erste Anmeldung mit HTTP 500 ab. Das neue Konto heißt jetzt `<name>-xxxx`; eine zu lange E-Mail-Adresse oder ein Fehler beim Anlegen endet mit der Meldung „nicht zugeordnet“ (Audit-Grund `sync`). Die Erstsynchronisierung macht nach fehlerhaften Einträgen weiter.
- Rechnungen: Über eine Zeitumstellung endete der Leistungszeitraum einen Tag zu früh. Das Ende wird jetzt kalendarisch berechnet.
- Kommentare: Zeilenumbrüche gingen beim Absenden ersatzlos verloren, aus zwei Zeilen wurde „Zeile 1Zeile 2“. Sie bleiben jetzt erhalten, im gespeicherten Kommentar und im Formular nach einem Fehler. Bereits gespeicherte Kommentare lassen sich nicht wiederherstellen, dort fehlen die Umbrüche in der Datenbank.

### Sicherheit
- Konsole: `user:unlock` setzte mit der Kontosperre auch die Zähler je IP-Adresse zurück, auch die eines Angreifers gegen das Konto. Diese Zähler entfernt der Befehl jetzt nur mit `--ip=<adresse>` und nur für diese Adresse; verbleibende nennt er als Warnung und in `data.per_address_attempts_kept`.
- Konsole: `user:mfa-reset` ließ Passkeys unberührt, sodass ein Passkey ohne PIN danach allein anmeldete. Der Befehl nennt sie jetzt und entfernt sie mit `--revoke-passkeys`.
- Sicherung: Ein Dump oder Datei-Archiv als symbolischer Link bestand die Prüfung; die Wiederherstellung brach dann erst nach Snapshot und Datenbank-Import ab, ein verschlüsselter Dump wurde von außerhalb eingespielt. Solche Sicherungen gelten jetzt als unvollständig.
- Konsole: `diagnose --output` schrieb den Bericht auch ins CMS-Verzeichnis und folgte hängenden Symlinks. Ziele im CMS-Verzeichnis lehnt der Befehl jetzt ab (`output_in_webroot`); die Datei hat vom Anlegen an 0600, und ein nachträglich getauschter Pfad endet mit `output_unwritable`, ohne fremde Dateien zu ändern.
- Sperrdateien: Symbolische Links, harte Links und Nicht-Dateien an der Stelle einer Sperrdatei werden abgelehnt (`lock_unavailable`), statt fremde Dateien zu leeren oder zu beschreiben. Marke und Ergebnis des OPcache-Resets werden ebenfalls nie über einen Link oder in eine Nicht-Datei geschrieben; `cache:opcache-reset` endet dann mit `marker_unwritable` (Exit 1).
- Konsole: Steuerzeichen aus Datenbank, Update-Quelle oder Plugins können im Textmodus keine Zeilen mehr vortäuschen und das Terminal nicht steuern (`Output::clean()`); das JSON bleibt unverändert.
- Konsole, Logger und Audit maskieren Zugangsdaten mit denselben Mustern, darunter `Authorization: Basic …` und URLs wie `redis://:passwort@host`.
- Konsole: Ohne PHP-Erweiterung `posix` lief die Konsole auch als root und trug als `os_user` den Besitzer von `cli.php` ein. Unter Linux liest sie die Benutzerkennung jetzt aus `/proc/self/status`; ist auch das nicht möglich, endet jeder Befehl außer `--version` und `help` ohne `--allow-root` mit Exit 4 (`root_unknown`). Windows ist nicht betroffen. `os_user` ist ohne `posix` `unknown`.
- SSRF-Schutz: IPv6-Site-Local-Adressen (`fec0::/10`) gelten als nicht öffentlich.
- cms-importer: Die DOCTYPE-Sperre beim XML-Import prüft den XML-Prolog strukturell (bis zum ersten Element) statt per Textsuche in den ersten 256 KiB. Ein DOCTYPE hinter langen Kommentaren oder Leerraum wird jetzt gesperrt; „<!DOCTYPE“ als Text im Inhalt (etwa in CDATA) sperrt nicht mehr fälschlich. Ist der Prolog nicht lesbar, gilt weiter die Textsuche.

## [4.3.1] - 2026-12-20

### Hinzugefügt
- Erweiterungen: Neuer Hook `cms_backup_database_restored` nach dem Datenbank-Import einer Wiederherstellung, vor dem Einspielen der Dateien. Er übergibt den Namen der Sicherung und ob noch ein Datei-Archiv folgt.
- Alarme: Neuer Alarm `payment.unexpected_renewal:<abo>` (Warnung), wenn der Zahlungsanbieter eine Verlängerung für ein hier unbekanntes oder gekündigtes Abo abbucht. Bestätigen entwarnt ihn.

### Behoben
- Wiederherstellung: `backup:restore` und die Wiederherstellung im Admin verloren den Wartungsmodus mit dem Datenbank-Import, weil die Sicherung die Einstellungen mit ihrem eigenen Stand zurückschrieb. Website und Cron liefen dadurch wieder, während die Dateien noch eingespielt wurden. Der Schalter wird jetzt direkt nach dem Import wiederhergestellt. Während des Imports gilt zusätzlich die Update-Sperre (höchstens eine Stunde), sodass Web, Cron und Konsole nicht in die halb importierte Datenbank schreiben.
- Alarme: Eskalierte ein bereits bestätigter Alarm auf eine höhere Schwere, blieb er bestätigt. Er erschien dann nicht als Admin-Hinweis und ließ sich nicht erneut bestätigen. Die Eskalation hebt die Bestätigung jetzt auf.
- Zahlungen: Kam die Zahlung eines Abo-Checkouts erst nach dem Storno der Bestellung an, lief das schon angelegte Abo beim Anbieter weiter, und jede weitere Abbuchung wurde still verworfen. Das Anbieter-Abo wird jetzt sofort beendet; der Alarm `payment.after_cancel` nennt Abo-ID und Ergebnis.
- Merkliste: Geplante Beiträge ließen sich vor ihrem Veröffentlichungsdatum merken und erschienen mit Titel und Link in der Merkliste und ihrer Anzahl.
- Medien: Editor.js prüfte Uploads gegen die Werkseinstellungen statt gegen die gespeicherten Medien-Einstellungen (Dateitypen, Größe).
- Community: Ein Thema auszublenden scheiterte unter Last gelegentlich mit `db_error` („Zustand wechselte wiederholt zwischen Lesen und Sperren“), wenn währenddessen mehrere Mitglieder zum ersten Mal im Thema antworteten. Das Thema blieb dann sichtbar. Jede solche Antwort verwarf den vorab gelesenen Autorenkreis, und nach drei Versuchen gab die Moderation auf. Ausblenden, Wiederherstellen und Freigeben eines Themas, das Löschen eines Themas und die Wiederherstellung aus dem Papierkorb bestimmen den Autorenkreis jetzt unter der Themensperre neu und sperren neue Autoren gleich mit. Gleichzeitige Antworten warten auf die Aktion, statt sie abzubrechen. Die Zähler waren auch vorher korrekt.

### Sicherheit
- LDAP: Die erste LDAP-Anmeldung übernahm ein lokales Konto mit derselben E-Mail-Adresse auch dann, wenn die Adresse nie bestätigt wurde. War die Registrierung offen und die E-Mail-Bestätigung aus, konnte sich so jemand vorab mit der Adresse eines Mitarbeiters registrieren und das Konto danach mitbenutzen. Übernommen werden jetzt nur aktive Konten mit bestätigter Adresse, ohne privilegierte Rolle und ohne Rolle mit MFA-Zwang. Bei der Übernahme wird das lokale Passwort ersetzt, bestehende Sitzungen enden.
- Medien: Über die Editor.js-Schnittstelle `/api/media` konnte jedes Mitglied mit einem Editor im Profil beliebige Dateitypen in öffentliche Ordner hochladen und die ganze Bildbibliothek auflisten. Mitglieder dürfen jetzt nur noch Bilder hochladen oder per Adresse laden, nur bei eingeschalteten Mitglieder-Uploads, nach den Mitgliederregeln (Typen, Größe) und in den eigenen Ordner `editorjs/user-<id>`. Datei-Uploads, Beitragsbilder und die Bildliste bleiben Administratoren vorbehalten.
- Wissensdatenbank: „Verwandte Artikel“ zeigte geplante Beiträge vor ihrem Veröffentlichungsdatum mit Titel, Kategorie und Link öffentlich an.

## [4.3.0] - 2026-12-14

### Hinzugefügt
- Betrieb: Gemeinsame, benannte Sperre für Hintergrundaufgaben. Jede Sperre ist eine Datei unter `cache/locks/<name>.lock` und gilt, solange der Prozess lebt, der sie hält. Bricht ein Lauf ab oder wird der Prozess beendet, ist die Sperre sofort wieder frei; liegen gebliebene Sperren gibt es nicht mehr. Die Datei zeigt, welche Quelle die Sperre hält, mit Prozess, Host und Startzeit.
- Konfiguration: Neue optionale Konstante `CMS_LOCK_PATH` für ein anderes Sperrverzeichnis. Es muss lokaler Speicher sein, den Webserver und Konsole gemeinsam nutzen; Verzeichnis und Dateien werden gruppenbeschreibbar angelegt.
- Betrieb: Gemeinsame Vorprüfung für Admin, Konsole und Cron mit Profilen für allgemeinen Zustand, Update, Datenbank-Update und Backup. Sie prüft PHP-Version, Datenbank, Erweiterungen, freien Speicher, Schreibrechte, Schema-Stand, eine laufende Update-Sperre und die letzte Sicherung; jede Zeile trägt einen festen Code (etwa `disk_low` oder `extension_missing`).
- Betrieb: Einheitliches Laufergebnis mit festen Exitcodes (0 erfolgreich, 1 Fehler, 2 Bedienfehler, 3 von der Vorprüfung gesperrt, 4 verweigert, 75 später erneut versuchen) und ein Filter, der Zugangsdaten, Token, Schlüssel sowie E-Mail- und IP-Adressen aus Ausgaben entfernt.
- Erweiterungen: Neue Hooks `cms_cron_callback_failed`, `cms_cron_run_finished`, `cms_backup_failed` und `cms_schema_update_failed`. Sie übergeben nur Namen, Typen und Fehlercodes, keine Meldungstexte.
- Konsole: Neuer Einstieg `cli.php` für die Kommandozeile mit Hilfe (`php cli.php help`), festen Exitcodes und Ausgabe als Text oder als genau ein JSON-Objekt (`--json`). Zerstörende Befehle fragen nach oder verlangen `--yes`; `--no-plugins` startet ohne Plugins. Jeder schreibende Befehl erzeugt einen Audit-Eintrag mit Quelle und Betriebssystem-Benutzer. Als root startet die Konsole nur mit `--allow-root`, während eines Core-Updates endet sie mit Exit-Code 75.
- Konsole: Befehle für den Betrieb. `status` zeigt Version, Schema, Wartungsmodus, Cron, Mail-Warteschlange, Sicherung und Speicher; `check` führt die Vorprüfung aus; beide liefern mit `--exit-on` eine Ampel als Exit-Code für Monitoring-Agenten. Dazu `diagnose` (redigierter Diagnosebericht als JSON), `maintenance:on` und `maintenance:off`, `cache:clear`, `cache:opcache-reset`, `cron:run`, `cron:status`, `queue:status`, `queue:run` und `queue:release-stale`.
- Cache: Den OPcache des Webservers kann die Konsole nur über eine Marke leeren; der nächste Web-Aufruf löst sie einmal ein.
- Konsole: Befehle für Datenbank, Update und Sicherung. `schema:status` und `schema:update` (mit `--backup` vorher eine Datenbanksicherung) für das Datenbank-Update, `update:check` und `update:preflight` mit denselben Prüfungen wie die Update-Seite, `backup:create` (voll oder nur Datenbank, mit `--offsite` samt Offsite-Kopie), `backup:list`, `backup:verify` mit Probe-Wiederherstellung und `backup:offsite-retry`. Ein Core-Update installiert die Konsole nicht. `schema:status` nennt, was offen ist: den Schema-Stand, fehlende Elemente oder nur den Versionsstand, denn nach dem Tausch der Dateien hebt schon der erste Aufruf das Schema an.
- Konsole: `backup:restore` spielt eine Sicherung ein, als Notfallweg, wenn das Web nicht mehr läuft. Der Befehl schaltet währenddessen den Wartungsmodus ein, legt wie im Admin vorher einen Rollback-Snapshot an und spielt ihn bei einem gescheiterten Import zurück. Eine Sicherung einer neueren Core-Version spielt er nur mit `--allow-newer` ein; mit `--keep-maintenance` bleibt die Wartung danach an.
- Konsole: Befehle für Inhalte und Datenschutz. `search:reindex` baut den Suchindex neu auf oder setzt einen laufenden Neuaufbau fort, `sitemap:regenerate` schreibt die Sitemap neu, `webhooks:deliver` sendet fällige Webhooks, `retention:run` wendet die Löschfristen an (alle oder mit `--rule` eine, mit `--dry-run` nur zählen). `search:reindex` und `webhooks:deliver` beenden sich mit `--max-seconds` nach einem Zeitbudget sauber und machen beim nächsten Aufruf weiter.
- Konsole: Befehle für Konten als Notfallzugang. `user:create` legt ein Konto an, `user:reset-password` setzt ein neues Passwort oder sendet einen Link zum Zurücksetzen, `user:unlock` hebt die Anmeldesperre eines Kontos auf, `user:mfa-reset` setzt die Zwei-Faktor-Anmeldung zurück und benachrichtigt das Konto. Passwörter nimmt die Konsole nur über STDIN an (`--password-stdin`, im Terminal ohne Echo), nie als Argument; die Passwort-Richtlinie gilt wie im Admin.
- Erweiterungen: Plugins können eigene Konsolenbefehle anmelden, über den neuen Filter `cms_cli_commands` und im eigenen Namensraum (`shop:sync`). Für sie gelten dieselben Regeln wie für die Befehle des Core: Bestätigung, Vorprüfung, Audit, Exitcodes. Einen Core-Befehl kann ein Plugin nicht ersetzen. Namen in Core-Bereichen wie `cache:` oder `user:` werden verworfen und als Hinweis gemeldet. `php cli.php help plugins` listet die Befehle aus Plugins. Mit `--no-plugins` sind sie abgeschaltet (Exit 4). Beispiel in der Plugin-Dokumentation.
- Datenbank: Schema v28 mit der neuen Tabelle `alert_state`. Sie hält je Alarm den Zustand (zuerst und zuletzt ausgelöst, Anzahl, letzte Zustellung, Entwarnung, Bestätigung); alle Zeiten in UTC. Das Datenbank-Update und die Integritätsprüfung kennen Tabelle, Spalten und Indizes.
- Rechte: Neues Recht `manage_alerts` für Alarm-Einstellungen und das Bestätigen von Alarmen. Administratoren haben es ab Werk, andere Rollen erhalten es nur über die Rollenverwaltung; bei der Registrierung lässt es sich nicht vergeben.
- Datenaufbewahrung: Neue Regel „Entwarnte Alarme“, Standard 90 Tage nach der Entwarnung.
- Alarme: Gemeinsamer Alarmdienst für Betrieb und Sicherheit. Je Alarm gibt es einen festen Schlüssel und einen Zustand; Wiederholungen im Cooldown der Schwere (30 Minuten für kritisch bis 24 Stunden für Hinweise) werden gezählt und nach Ablauf stündlich zusammengefasst, eine höhere Schwere geht sofort hinaus. Höchstens 20 Alarm-Mails je Stunde (einstellbar). Titel, Text und Kontext werden vor dem Speichern von Zugangsdaten, Token, E-Mail- und IP-Adressen bereinigt.
- Alarme: Zustellung als Admin-Hinweis (Schwere als Text, Fehler bleiben bis zur Bestätigung sichtbar), als Webhook-Ereignis `alert.raised` und per Mail an bis zu fünf Adressen aus „Alarm-E-Mail“. Kritische Alarme und Fehler gehen direkt hinaus, Warnungen über die Mail-Warteschlange; Alarme der Warteschlange selbst nur direkt.
- Erweiterungen: Neue Hooks `cms_alert_raised` (nach jeder Zustellung eines Alarms) und `cms_alert_resolved` (nach einer Entwarnung), etwa für Chat-Dienste.
- Alarme: Gescheiterte Cron-Läufe, werfende Cron-Aufgaben, gescheiterte Sicherungen und Offsite-Kopien, ein kritisches Core-Update, eine gescheiterte Update-Installation, ein gescheitertes Datenbank-Update und ein abgeschalteter Webhook-Empfänger lösen jetzt einen Alarm aus. Der nächste gelungene Lauf, die nächste Sicherung oder das Wiedereinschalten entwarnt ihn. Eine belegte Sperre löst keinen Alarm aus; vor dem Datenbank-Update auf Schema v28 bleiben die Quellen still.
- Erweiterungen: Neue Hooks `cms_cron_hook_finished`, `cms_update_core_checked`, `cms_update_install_failed`, `cms_update_installed`, `cms_schema_updated`, `cms_webhook_endpoint_enabled` und `cms_webhook_endpoint_deleted`; `cms_backup_created` übergibt zusätzlich den Typ der Sicherung (`full` oder `database`).
- Alarme: Stündliche Prüfer melden Zustände, die kein Ereignis auslösen: ein seit über zwei Stunden (bzw. dem doppelten Intervall des Zeitplans) stehender Cron, eine zu alte letzte Sicherung (Standard 26 Stunden), Mails, die länger als 30 Minuten auf den Versand warten, endgültig aufgegebene Mails der letzten sieben Tage, weniger als 2 GB (Warnung) bzw. 1 GB (kritisch) freier Speicher und ein seit über einer Stunde ausstehendes Datenbank-Update. Ist der Zustand behoben, entwarnt der nächste Lauf. Den stehenden Cron prüfen zusätzlich die Aufrufe im Admin, weil er sich selbst nicht melden kann.
- Konsole: `alerts:check` lässt die Prüfer sofort laufen und nennt die gemeldeten Zustände; scheitert ein Prüfer, endet der Befehl mit Exit 1.
- Konsole: `alerts:list` zeigt die offenen und unbestätigten Alarme (wahlweise nur offene oder eine Quelle), `alerts:test` löst einen Testalarm aus, auf Wunsch nur über einzelne Kanäle (`--channel=admin,webhook,mail`), `alerts:ack` bestätigt einen Alarm. Vor dem Datenbank-Update auf v28 enden sie mit Exit 3.
- Konsole: `community:recount` berechnet die Community-Zähler (Antworten, Reaktionen, letzter Beitrag, Anhänge, Foren- und Mitgliederzahlen) aus den Daten neu und korrigiert nur abweichende Werte. `--dry-run` zeigt die Abweichungen ohne Änderung, `--forum=<id>` beschränkt den Lauf auf ein Forum. Der Lauf sperrt Thema für Thema und darf neben laufenden Antworten und Reaktionen stattfinden; ein zweiter schreibender Lauf endet mit Exit 75.
- Alarme: In den ersten 24 Stunden nach dem Datenbank-Update auf v28 melden die Prüfer (außer dem Speicherplatz) nur im Admin-Hinweis und nicht per Mail oder Webhook, damit ein frisch aktualisiertes System nicht wegen älterer Zustände mailt.
- Alarme: Die Seite *Monitoring → E-Mail-Benachrichtigungen* heißt jetzt *Monitoring → Alarme* (Adresse unverändert). Sie zeigt die offenen und die noch unbestätigten Alarme, die sich dort bestätigen lassen, dazu die Alarm-Einstellungen (Mindestschwere je Kanal, Cooldowns, Mail-Budget, Entwarnungsmail, Grenzen für Sicherung und Mail-Warteschlange) und einen Testalarm in wählbarer Schwere, der sofort entwarnt wird. Ändern, Bestätigen und Testalarm erfordern das Recht `manage_alerts`.
- Erweiterungen: Plugins melden eigene Alarmtypen über den neuen Filter `cms_alert_types` an (Schlüssel `plugin:<slug>:<typ>`, Bezeichnung, Standard-Schwere, bis zu fünf Schwellen mit Grenzen). *Monitoring → Alarme* zeigt sie je Plugin mit Ein/Aus, Schwere und Schwellen; das Plugin liest die eingestellte Schwelle mit `AlertService::threshold()`. Der Alarmdienst nimmt von Plugins nur angemeldete, eingeschaltete Typen unter der eigenen Quelle an. Wird ein Plugin deaktiviert oder gelöscht, werden seine offenen Alarme entwarnt.
- Anmeldung: Mit eingerichtetem LDAP lässt sich das öffentliche Login `/cms-login` mit dem Firmenkonto nutzen. Die neue Einstellung „Im öffentlichen Login anzeigen“ unter *Benutzer → Einstellungen → LDAP* zeigt dort den Knopf „Mit Firmenkonto anmelden“; ausgeschaltet (Standard) ist das Formular nur unter `/cms-login?method=ldap` erreichbar. Beim ersten Anmelden entsteht das lokale Konto wie bei der Erstsynchronisierung. Fehlversuche zählen zur selben Anmeldesperre wie beim Passwort-Login (IP und Konto); ist der Verzeichnisserver nicht erreichbar, bricht die Anmeldung nach `LDAP_TIMEOUT` mit einer eigenen Meldung ab und zählt nicht als Fehlversuch. Deaktivierte lokale Konten bleiben gesperrt, die Zwei-Faktor-Prüfung gilt wie beim Passwort-Login. Das Audit-Log nennt bei `ldap_login_failed` den Grund (falsche Zugangsdaten, Server nicht erreichbar, keine Zuordnung, deaktiviert).

### Geändert
- Cron: Lauf- und Mail-Sperre nutzen die neue Sperre (`cache/locks/cron.lock` und `cache/locks/mail-queue.lock`) statt `cache/.cron-run.lock` und `cache/.cron-mail.lock`. Für den Übergang werden die alten Dateien mitgeprüft und mitgehalten: Ein noch laufender Cron der Version 4.2 blockiert den neuen und umgekehrt.
- Cron: Lässt sich das Sperrverzeichnis nicht anlegen, meldet der Lauf `lock_unavailable` und schreibt einen Eintrag ins Fehlerprotokoll, statt „läuft bereits“ zu melden.
- Datenbank-Update: Läuft nur noch einmal gleichzeitig. Ein zweiter Lauf bricht vor jeder Änderung mit „Ein Datenbank-Update läuft bereits seit …“ ab; `update.php` endet auf der Konsole dann mit Exit-Code 75, damit Deploy-Skripte den Lauf später wiederholen können.
- Backups: Erstellung, Wiederherstellung und das Nachholen offener Offsite-Kopien schließen sich gegenseitig aus. Ein zweiter Vorgang bricht mit „Ein Backup oder eine Wiederherstellung läuft bereits seit …“ ab; der Cron holt die Offsite-Kopien im nächsten Lauf nach.
- Datenaufbewahrung: Cron-Lauf und die Knöpfe „Alle Regeln jetzt ausführen“ und „Jetzt ausführen“ laufen nicht mehr gleichzeitig; die Seite meldet dann, dass die Datenaufbewahrung bereits läuft.
- Updates: Die Installationssperre nutzt die gemeinsame Sperre; die Datei aus 4.2 wird für den Übergang mitgehalten.
- Mail-Warteschlange: „Worker jetzt ausführen“ in den Mail-Einstellungen nimmt dieselbe Sperre wie der Cron und meldet einen laufenden Worker, statt einen zweiten Durchgang daneben zu starten.
- Updates: Die Vorabprüfung der Update-Seite nutzt die gemeinsame Vorprüfung. Neu sind die Zeilen „Update-Sperre“ und „Wartungsmodus“ (nur ein Hinweis, solange er aus ist); beim Core-Update weist die Seite auf eine fehlende oder mehr als 24 Stunden alte Sicherung hin, ohne die Installation zu sperren.
- Audit: Das Datenbank-Update schreibt bei jedem Lauf einen Eintrag (erfolgreich oder fehlgeschlagen) und meldet Fehler im Log-Kanal `schema`. Einträge, die während eines Cron-Laufs entstehen, tragen Quelle, Betriebssystem-Benutzer und Task.
- Datenbank-Update: `update.php` auf der Konsole ist ein Alias von `cli.php schema:status` bzw. `schema:update`. Ausgabe und Exit-Codes bleiben gleich; ein Lauf schreibt zusätzlich den Audit-Eintrag `cli.schema:update`.
- Konsole: Pflichtoptionen eines Befehls werden vor dem Start des CMS geprüft; die Hilfe kennzeichnet sie mit „(Pflicht)“.
- Sicherheits-Alarme: Das Datenbank-Update übernimmt die Zeitpunkte der letzten Sicherheits-Alarmmails (Brute-Force, AntiSpam, Firewall) aus `security_alerts.last_sent` als bereits zugestellt und entwarnt nach `alert_state`, umgerechnet nach UTC. So geht nach dem Update keine Alarmmail doppelt hinaus.
- Datenschutz: Beim Löschen eines Kontos wird die Bestätigung eines Alarms durch dieses Konto entfernt; der Alarm selbst bleibt.
- Sicherheits-Alarme: Der stündliche Scan meldet überschrittene Schwellen an den Alarmdienst (`security.bruteforce`, `security.antispam`, `security.firewall`, je als Warnung) statt selbst eine Mail zu senden. Schwellen, Fenster und Cooldown bleiben; die Mail kommt wie bisher nur mit beiden Schaltern, der Admin-Hinweis auch ohne. Der Scan läuft jetzt stündlich unabhängig vom Mail-Schalter, und eine Art unter ihrer Schwelle wird entwarnt. Die Alarmtexte enthalten keine IP-Adressen mehr, auch keine gekürzten. Die Audit-Einträge `security.alerts.sent` und `security.alerts.send_failed` bleiben bis 4.4 erhalten.
- Installer: Die erzeugte `config.php` leitet die Konsole ohne `config/app.php` nicht zum Installer weiter, sondern beendet sie mit einer Meldung, wie schon den Cron.
- Monitoring: Unter „Empfänger-E-Mail“ lassen sich bis zu fünf Adressen eintragen, durch Komma getrennt; ungültige Adressen lehnt das Speichern ab. Die Test-E-Mail geht an die erste Adresse.
- Zahlungen: Meldet der Anbieter eine Zahlung für eine stornierte Bestellung, bleibt sie storniert und es wird nichts freigeschaltet. Statt das Ereignis still zu ignorieren, steht es als fehlgeschlagen mit dem Hinweis „Zahlung nach Storno“ in der Ereignisliste, und der Alarm `payment.after_cancel` (Warnung) meldet es als Admin-Hinweis, per Webhook und per Mail. Die Erstattung erfolgt im Dashboard des Anbieters; das Bestätigen des Alarms entwarnt ihn.
- Zahlungen: Monats- und Jahresabos bleiben am Monatsende. Ein Monatsabo ab dem 31.01. läuft bis zum 28.02. (im Schaltjahr 29.02.) statt bis zum 03.03.; das gilt für das Periodenende ohne Angabe des Anbieters, den Leistungszeitraum der Rechnung und die nächste Abrechnung beim Zuweisen eines Pakets, jeweils in der Zeitzone der Seite.
- Zahlungen: Die Erstattung einer früheren Periode beendet das Abo nicht mehr, wenn eine neuere Zahlung die aktuelle Periode deckt. Die Bestellung wird als erstattet markiert und erhält ihre Stornorechnung, das Ereignis trägt den Hinweis „Erstattung einer früheren Periode“.
- Rechnungen: Überlange Wörter (Firmenname, Paketname, Bestellnummer, Fußnote) brechen im PDF um, statt über den Seitenrand zu laufen.
- Community: Wird eine Antwort gelöscht, die als Lösung markiert war, gilt das Thema nicht mehr als gelöst und die Lösungszahl des Autors sinkt. War sie der einzige Beitrag mit Anhang, verliert das Thema die Anhang-Markierung. Bisher blieben beide stehen.
- Community: Eine Antwort in einem wartenden oder ausgeblendeten Thema zählt in der Beitragszahl des Autors erst, wenn das Thema veröffentlicht ist. Bisher zählte sie sofort und bei der Freigabe des Themas ein zweites Mal. Bestehende Abweichungen korrigiert `community:recount`.
- WordPress-Import (Plugin `cms-importer` 3.2.0): Der WXR-Import läuft in Schritten von höchstens rund 20 Sekunden statt in einer einzigen Anfrage, damit er hinter einem Proxy wie nginx (Standard 60 s) nicht mehr mit 504 abbricht. Nach jedem Eintrag stehen Position und Zähler im selben Import-Log; die Oberfläche sendet den nächsten Schritt selbst und zeigt „Importiere… X von Y Einträgen“, wartet bei einem noch laufenden Schritt und wiederholt Server- oder Netzfehler bis zu dreimal. Ohne JavaScript und im Import-Protokoll setzt der Knopf „Fortsetzen“ einen unterbrochenen Import an der gespeicherten Position fort. Bilder eines Eintrags, der das doppelte Zeitbudget überschreitet, bleiben extern verlinkt. Das Zeitbudget ändert der Filter `cms_importer_step_seconds`. Ein zweiter Import derselben Datei überspringt wie bisher alle vorhandenen Einträge.

### Sicherheit
- Webserver: `.htaccess` und das nginx-Beispiel sperren `cli.php`. Ein Aufruf über das Web erhält ohnehin nur 404 ohne Inhalt, noch bevor die Konfiguration geladen wird. Eigene nginx-Konfigurationen sollten `cli.php` in die Sperrregel für `config.php` aufnehmen.
- Webhooks: Ein neues oder geändertes Ziel wird beim Speichern aufgelöst wie bei der Zustellung. Hosts, die sich nicht auflösen lassen oder auf eine private oder lokale Adresse zeigen (auch über IPv6), lehnt das Formular gleich ab, statt dass erst die erste Zustellung scheitert. Umbenennen oder Abschalten eines Empfängers mit unverändertem Ziel fragt kein DNS ab.
- Zahlungen: Stripe-Ereignisse müssen `livemode` passend zum Modus tragen. Im Testmodus wird ein Live-Ereignis abgelehnt, im Live-Modus ein Test-Ereignis, auch wenn die Signatur stimmt. Dasselbe Webhook-Geheimnis für Test und Live lässt sich nicht mehr speichern.

## [4.2.24] - 2026-12-13

Dokumentations-Release. Am Funktionsumfang und an der Datenbank ändert sich nichts.

### Geändert
- Changelog: Neu gegliedert nach „Keep a Changelog“, mit ISO-Datum je Version und ohne Verweise auf andere Dokumente. Die zuvor ausgelagerte Historie steht wieder hier: die Vorversionen 0.5 bis 0.9 in einem gemeinsamen Abschnitt, die Reihen 1.0 bis 3.5 je Minor-Version zusammengefasst, ab 4.0 jede Version einzeln. Die Versionen 4.2.1 bis 4.2.20 tragen das Datum, an dem ihr Pull Request gemergt wurde.
- README: Neu aufgebaut mit Überblick, Funktionen, Voraussetzungen, Schnellstart, Update, Projektstruktur und Hinweisen zu Themes, Plugins und Sicherheitsmeldungen. Badges zeigen Datenbankschema v27 und verlinken auf die richtigen Ziele.
- Dokumentation: Alle Seiten mit dem Code von 4.2.23 abgeglichen. Menüpfade, Standardwerte, Grenzwerte und Cache-Zeiten korrigiert, fehlende Funktionen aus 4.1 und 4.2 ergänzt (unter anderem Papierkorb, Zeitleiste, Vorfallsanzeige, Rechtstexte im Block-Editor, unsignierte Update-Pakete, Löschfristen) und defekte Links repariert.

## [4.2.23] - 2026-12-13

### Hinzugefügt
- Editor.js: Neuer Block „Vorfallsanzeige“ (`incidents`) für Vorfälle bei einem Anbieter in Cloud, On-Premises oder hybrid. Arten: Ausfall, Beeinträchtigung, Sicherheitsvorfall, Sicherheitslücke, Datenschutzvorfall, Wartung, Update / Patch sowie Änderung / Ankündigung.
- Vorfallsanzeige: Bis zu 50 Vorfälle je Block mit Name, Beginn und Ende (Uhrzeit optional, ohne Ende „andauernd“), berechneter Dauer, Zeitzone MEZ/MESZ oder UTC, Schweregrad, Status, betroffenen Diensten, Regionen und Kennung des Anbieters.
- Vorfallsanzeige: Je Vorfall lassen sich Auswirkung, Ursache laut Hersteller, Bewertung einer Behörde, Workaround, „behoben in“, bis zu 6 Links und ein Verlauf mit bis zu 20 Statusmeldungen erfassen.
- Vorfallsanzeige: Für Sicherheitslücken gibt es CVE-Kennungen (verlinkt auf cve.org), den CVSS-Basiswert mit Einstufung und Vektor sowie die Markierung „aktiv ausgenutzt“.
- Vorfallsanzeige: Darstellungen Zeitstrahl, Kompakt und Kacheln, sortiert nach Beginn oder in der Reihenfolge des Editors. Besucher filtern im Frontend nach Schweregrad, Art, Status und „nur offene“.
- Editor: Blockauswahl und SEO-Analyse kennen den neuen Block.

## [4.2.22] - 2026-12-13

### Behoben
- Rechtstexte: „Bereich speichern“ übernahm den Text nur in die Einstellungen, nicht in die zugeordnete Seite. Die Seite erhält den Text jetzt beim Speichern; Titel, Adresse und Status bleiben unverändert, es entsteht eine Revision.
- Rechtstexte: Ohne zugeordnete Seite legt das Speichern keine neue Seite an. Jede aktualisierte Seite wird gemeldet und im Audit-Log als `legal.page.content_sync` erfasst.
- Rechtstexte: Blöcke wie Abstand, Spalten, Bild, Button, Akkordeon oder Bild + Text gingen beim Speichern verloren. Rechtstexte erlauben jetzt dieselben Editor.js-Blöcke wie Seiten und werden genauso bereinigt.

## [4.2.21] - 2026-12-13

### Hinzugefügt
- Editor.js: Neuer Block „Zeitleiste“ (`timeline`) für Beiträge und Seiten mit bis zu 25 Einträgen. Jeder Eintrag hat Jahr, Monat oder eine eigene Bezeichnung, Titel, formatierten Text, Bild oder Video, Link und optional eine Kennzeichnung als Meilenstein.
- Zeitleiste: Sechs Darstellungen, darunter eine horizontale Zeitachse als Tabs mit Tastaturbedienung, Kompakt (Liste), Kacheln (Raster) und Großformat (Story). Einträge werden bei Hover und Fokus hervorgehoben und beim Scrollen eingeblendet.
- Zeitleiste: Option „Ausblick“ je Eintrag. Das Jahr erscheint dann zum Beispiel als „2030+“, mit Kennzeichnung und gestricheltem Stil.
- Zeitleiste: Stylesheet und Skript werden nur auf Seiten mit Zeitleiste geladen. Die Ausgabe arbeitet nur mit Klassen und verträgt sich mit der CSP.

### Geändert
- Mitgeliefert werden Theme `cms-default` 1.1.1 (Änderungen aus 4.2.12 bis 4.2.14) und Plugin `cms-importer` 3.1.1 (Änderungen aus 4.2.13).

## [4.2.20] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Behoben
- Mail-Warteschlange: Ein Job, dessen Versand den Worker hart abbrach (Speicher- oder Zeitlimit, etwa bei großem Anhang), wurde nach Ablauf der Sperre immer wieder freigegeben und brach jeden Lauf an derselben Stelle ab. Hat er keine Versuche mehr, gilt er jetzt als endgültig fehlgeschlagen (`stale_lock`).
- LDAP: Die Konfiguration passt jetzt zu LdapRecord 3 (ldaps über `use_tls`, StartTLS über `use_starttls`). Das Zeitlimit gilt auch für StartTLS, Bind und Suche und lässt sich mit `LDAP_TIMEOUT` einstellen.
- Backup: Das Zeitlimit für S3 richtet sich nach der Datenmenge (30 s plus 1 s je 64 KB, höchstens 300 s). Verbindungstest und kleine Anfragen hängen nicht mehr bis zu 300 s.

### Sicherheit
- CSV-Exporte: Formulareinsendungen, Newsletter-Abonnenten und Download-Statistik prüften nur das erste Zeichen auf Formelzeichen; führende Leerzeichen und Vollbreiten-Zeichen (`＝＋－＠`) kamen durch. Alle drei nutzen jetzt den Formelschutz der übrigen Exporte (Tabulator als Präfix statt `'`).
- Logging: Das Log maskiert auch zusammengesetzte Namen wie `client_secret=`, `access_token=` und `secret_key=` sowie Geheimnisse in JSON-Schreibweise.

## [4.2.19] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Behoben
- KI: Gleichzeitige Anfragen brachen auf MariaDB und MySQL mit Deadlock ab, obwohl das Kontingent frei war (bei 8 parallelen Benutzern scheiterten 55 bis 62 von 80 Anfragen). Zählerzeilen entstehen jetzt unter exklusiver Sperre, nach einem Deadlock wird die Reservierung kurz wiederholt.

## [4.2.18] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Behoben
- Backup: Wiederherstellungen in einer anderen Zeitzone der Datenbanksitzung (Zeitumstellung, Umzug) verschoben alle `TIMESTAMP`-Werte. Der Dump wird jetzt in UTC geschrieben.
- Backup: Scheiterte eine Wiederherstellung mittendrin, blieb ein halb eingespielter Stand zurück. Jetzt wird sofort der Rollback-Snapshot zurückgespielt; ein Dump ohne Abschlusszeile gilt als gekürzt.
- Backup: Spaltennamen mit `'` brachen die Wiederherstellung ab, Tabellen mit Bindestrich im Namen fehlten im Backup.
- Backup: Beschädigte, gekürzte oder manipulierte Backups und Backups mit fehlendem Schlüssel werden abgelehnt, ohne die Datenbank anzufassen.
- Backup: Unter MySQL 8.0 fehlten Spalten mit `DEFAULT CURRENT_TIMESTAMP` im Backup, nach einer Wiederherstellung trugen Beiträge, Benutzer, Bestellungen und Protokolle den Zeitpunkt des Einspielens. Berechnete Spalten werden jetzt an `VIRTUAL`, `STORED` oder `PERSISTENT` erkannt.
- nginx: Die Beispielkonfiguration ließ sich nicht laden (Regex mit `{}` ohne Anführungszeichen). Sie leitet jetzt auch `/admin/` und `/member/` über den Router.

### Sicherheit
- Webserver: Editor-Sicherungen mit `~` am Ende (etwa `index.php~`) lieferte Apache als Quelltext aus. `.htaccess` und das nginx-Beispiel sperren diese Dateien jetzt.
- nginx: Das Beispiel sperrt Dateien im Wurzelverzeichnis, Skripte in `uploads/` in jeder Schreibweise und Metadaten unter `assets/`. Uploads werden mit `nosniff` und CSP ausgeliefert.
- Monitoring: Die Sicherheitsalarm-Mail kürzte komprimierte IPv6-Adressen wie `2001:db8::1` nicht. Sie werden jetzt auf 48 Bit gekürzt.
- Diagnosebericht: Der Bericht für den Support enthielt E-Mail-Adressen und volle Client-IPs aus Logzeilen. Adressen erscheinen jetzt nur mit Domain, IPs gekürzt (IPv4 ohne letztes Oktett, IPv6 auf 48 Bit).

## [4.2.17] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Hinzugefügt
- Rechtstexte: Alle Rechtstexte unter `/admin/legal-sites` werden im Block-Editor (Editor.js) bearbeitet und als JSON gespeichert. Vorhandenes HTML wird verlustfrei umgewandelt.
- Rechtstexte: Das Profilformular zeigt die erkannten Website-Funktionen und warnt bei Abweichungen. Eine Übernahme ändert nur das Formular.

### Geändert
- Rechtstexte: Speichern und Veröffentlichen geht nur mit dem Haken „Rechtstexte geprüft“. Jeder Bereich zeigt einen Prüfvermerk („geprüft am … von …“), das Audit-Log erhält den Eintrag `legal.texts.reviewed`.
- Rechtstexte: Generierte Texte enthalten keinen Prüfhinweis „Technische Vorlage“ und keinen Herkunftshinweis „DACH-Profil“ mehr. Gespeicherte Texte und veröffentlichte Seiten werden einmalig bereinigt (mit Revision und Audit-Eintrag), Vorlagenversion 2026.12.13.

### Behoben
- Reichweitenmessung: Angemeldete galten als eingewilligt, Gäste nie. Seitenaufrufe und Web-Vitals werden jetzt für alle nur mit der Einwilligung „Statistik“ aus dem Banner erfasst.
- Consent: Nach einem Widerruf liefen bereits geladene Tracker weiter. Der Widerruf löscht jetzt die Cookies gestarteter Anbieter und lädt die Seite neu.
- Wartungsmodus: Impressum, Datenschutzerklärung und Barrierefreiheitserklärung bleiben erreichbar und sind auf der Wartungsseite verlinkt.
- Rechtstexte: Links auf die Pflichtseiten fehlen nicht mehr im Fuß des Mitgliederbereichs, die Barrierefreiheitserklärung ist auf den Anmeldeseiten verlinkt, das Impressum in Cookie-Banner und Cookie-Dialog.
- Rechtstexte: „Seite erstellen“ veröffentlicht den gespeicherten, geprüften Text, statt ihn mit der Vorlage zu überschreiben.
- Rechtstexte: Der Prüfhinweis generierter Texte ist grammatisch korrigiert.

### Sicherheit
- Consent: Der Dialog „Auswahl anpassen“ hatte alle optionalen Kategorien vorgewählt und gesperrt. „Auswahl speichern“ ohne Änderung erlaubte so Statistik und Marketing.
- Datenschutz: Einbettungen von YouTube, Vimeo und Google Maps erscheinen als Zwei-Klick-Platzhalter mit der Consent-Kategorie „Externe Medien“. `frame-src` erlaubt genau diese Hosts.
- Datenschutz: Die Funktionsnutzungsstatistik erfasst Angemeldete nur mit Einwilligung in „analytics“. Solange sie aktiv ist, nennt die Datenschutz-Vorlage sie in Abschnitt 9a.
- 404-Monitor: Die volle Client-IP wurde gespeichert, ohne verwendet zu werden. Sie wird jetzt wie bei Seitenaufrufen gekürzt (IPv4 letztes Oktett, IPv6 auf 48 Bit).
- Konten: Beim endgültigen Löschen blieben Sitzungsregister, Passkeys, SSO-Verknüpfungen, Passwort-Verlauf, Abos samt Nutzung, Gruppenzuordnungen und KI-Nutzung stehen. Diese Daten werden jetzt mitgelöscht; Bestellungen, Rechnungen, Protokolle und Inhalte bleiben.
- Datenschutz: Kommentare gelöschter Konten und Gast-Kommentare aus Löschanträgen verlieren Name, E-Mail, IP und Kontobezug. Der Kommentartext bleibt.
- Selbstauskunft: Der Export unter `/member/privacy` enthält jetzt auch eigene Kommentare, Favoriten, Benachrichtigungen, Nachrichten, Bestellungen, Abos, Feed-Abos, Gruppen, SSO-Verknüpfungen, Passkeys und Sitzungen, jeweils ohne Sitzungsinhalte, Schlüssel oder Anbieter-Kennungen.
- Admin-Auskunft: Unter „Recht & Datenschutz › Auskunft & Löschen“ entsteht zusätzlich eine Datei mit den Kontodaten des Kerns, ohne Konto mit Gast-Kommentaren und Gast-Bestellungen der Adresse. Sie liegt im privaten Speicher und wird nach 30 Tagen gelöscht.
- Auskunft: Selbst- und Admin-Auskunft enthalten jetzt auch die KI-Nutzung (Kontingent-Zähler).
- Löschfristen: Das Sicherheitsprotokoll (IP und Browserkennung abgewiesener Anfragen) wurde nur bei eingeschalteter Firewall gelöscht. Die neue Regel `security_log` löscht täglich nach 7 Tagen (änderbar über `cms_data_retention_days`).

## [4.2.16] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Hinzugefügt
- Lizenzen: Das Paket enthält eine Liste aller 95 eingebundenen Fremdkomponenten mit Lizenz und Fundort des Lizenztexts. Fehlende Lizenztexte (u. a. HTMLPurifier, `poliander/cron`, Editor.js mit 27 Tools, Tabler, Bootstrap, Popper, DejaVu-Schriften) liegen jetzt bei.

### Geändert
- Lizenz: 365CMS steht jetzt unter `AGPL-3.0-or-later`. Die bisherigen Angaben (MIT bzw. „Source-Available, No-Resale“) vertrugen sich nicht mit `poliander/cron` (GPL-3.0-or-later). Versionen bis 4.2.0 bleiben unter ihren damaligen Bedingungen.

### Behoben
- Consent: Ohne gespeicherte Entscheidung rief sich das Consent-Skript endlos selbst auf („Maximum call stack size exceeded“ auf jeder Theme-Seite).
- Editor: Die Embed-Vorschau nutzt youtube-nocookie.com, Vimeo mit `dnt=1` und Google Maps, statt Rahmen zu zeigen, die die CSP blockiert. Eingefügte Einbettungslinks werden wieder zu Embed-Blöcken.
- Bibliotheken: Für den Editor-Anker überwachte die Schwachstellenprüfung das falsche Paket (`editorjs-anchor` statt `@coolbytes/editorjs-anchor` 1.0.8). Lücken im ausgelieferten Paket wären nicht gemeldet worden.

### Sicherheit
- Mailversand: `symfony/mailer` auf 8.1.12 aktualisiert. Mit Verschlüsselung „TLS“ konnte ein Angreifer zwischen Webserver und SMTP-Server die Verbindung auf Klartext herabstufen, SMTP-Passwort und Mails liefen dann unverschlüsselt (CVE-2026-133751, CVE-2026-133755).
- Bibliotheken: DOMPurify von 3.4.17 auf 3.5.0 (CVE-2026-144292, CVE-2026-140391) und `symfony/serializer` von 8.1.11 auf 8.1.12 (CVE-2026-133761, CVE-2026-133752) aktualisiert.
- Bibliotheken: Carbon auf 3.15.2 aktualisiert (CVE-2026-141398, CVE-2026-140253). Lange Eingaben an `isoFormat()`, `translatedFormat()` und `CarbonInterval::fromString()` brauchten quadratische Rechenzeit; 365CMS übergibt solche Eingaben nicht.

## [4.2.15] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Geändert
- Logging: `error.log` wird täglich rotiert und unterliegt der Löschfrist. `LOG_LEVEL` wird unabhängig von Groß- und Kleinschreibung ausgewertet.

### Behoben
- Cron: Warf ein Listener von `cms_cron_hourly` einen Fehler, liefen weder die übrigen Listener noch Mail-Warteschlange und Feed-Abruf; bei `cms_cron_daily` fielen die übrigen Listener aus. Jeder Listener läuft jetzt einzeln abgesichert, der Fehler steht im Log-Kanal `cron`.
- Zahlungen: Scheiterte nach einem internen Fehler im Zahlungs-Webhook auch das Entfernen des Ereignisses, blieb das unbemerkt und die Wiederholung des Anbieters wurde als Duplikat verworfen. Der Fall wird jetzt als kritisch protokolliert, auch im Audit-Log.
- Logs: Die Log-Ansicht bleibt bei ungültigem UTF-8 und angeschnittenen großen Dateien lesbar.
- Downloads: Die CSV der Download-Statistik wendete den Formelschutz doppelt an.

### Sicherheit
- Anmeldung: Meldungen der Ratenbegrenzung bei Passwort-Reset, E-Mail-Bestätigung und E-Mail-Änderung schrieben die volle IP-Adresse in die Logdateien. Sie wird jetzt gekürzt; volle Adressen stehen nur noch im Sicherheitsprotokoll (7 Tage) und im Audit-Log.
- Logging: IPv6-Adressen in Warnmails und im Performance-Audit werden gekürzt.

## [4.2.14] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Behoben
- Barrierefreiheit: Hilfstexte und helle Abzeichen in Admin, Mitgliederbereich und Theme erreichten nur 1,8:1 bis 4,4:1 (151 Stellen auf 25 Seiten). Sie erreichen jetzt 4,5:1; die Tokens `--color-text-secondary` und `--color-text-tertiary` sind jetzt definiert.
- Admin: Tabler-Statusfarben, Badges, Alerts, Hilfstexte, Avatare sowie Sekundärtext in Hinweisflächen und Umriss-Buttons erreichen 4,5:1.
- Admin: 27 von 32 Dialogen hatten keinen zugänglichen Namen. Beim Öffnen wird jetzt der Titel als Name gesetzt.
- Admin: Schalter, Schließen-Knöpfe und Editor-Blöcke haben Namen und Rollen, scrollbare Bereiche sind per Tastatur erreichbar, Zielflächen messen mindestens 24 px. Die Tabellenverwaltung lässt sich mit Pfeiltasten sortieren.
- Admin: Kartenköpfe, Raster, Customizer und Medienfilter scrollen bei 320 px nicht mehr waagerecht.
- Mitgliederbereich: Kein seitliches Scrollen mehr bei 320 px Breite und bei 200 % Zoom (576 bis 991 px).
- Formulare: Der Fokusrahmen der Eingabefelder hat mindestens 3:1 Kontrast zur Fläche.
- Theme: Der Seitenfuß wird nur noch über `.site-footer` gestaltet. Rechtslinks im Mitgliederbereich, Karten-Fußzeilen und der Link auf der Kontaktseite haben ausreichend Kontrast.
- Theme: Fokusrahmen von „Nach oben“, Newsletter-Feld und Einbettung mit mindestens 3:1. Das mobile Menü hält den Fokus und gibt ihn beim Schließen zurück.
- Editor.js: Checkliste mit Label, Tabellenbereich per Tastatur erreichbar und nummeriert benannt, Tabellenkopf und Nebentext mit 4,5:1, Lightbox-Link benannt.
- Downloads, Wissensdatenbank, Community: Kontrast verbessert, Linknamen nennen die Dateigröße, leere Tooltips sind ausgeblendet, kein zweites `main`-Element mehr, Umbruch bei 320 px ohne seitliches Scrollen.
- Community: Die Pfeilknöpfe der Editor-Werkzeugleiste haben einen Namen, der Melde- und Moderationsdialog ist über seine Überschrift benannt. Die Beitragsaktionen übernehmen nicht mehr die dunkle Fußgestaltung des Themes.

## [4.2.13] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Hinzugefügt
- Einstellungen: Kontaktangaben lassen sich unter „Einstellungen › Allgemein“ pflegen.
- Customizer: Felder für den Footer-Menübereich und das Newsletter-Widget. Die Wissensdatenbank hat einen Schalter für strukturierte Daten.
- Cron: Die Cron-Statusseite zeigt, wann welche Aufgabe scheiterte und woran (fehlgeschlagene Schritte oder Ausnahmeklasse). Der Admin-Hinweis „Cron-Lauf fehlgeschlagen“ verweist dorthin.

### Entfernt
- Wirkungslose Optionen `layout.show_category_bar` und `allow_export_excel` (Plugin `cms-importer`).

### Behoben
- Performance: Die Performance-Seite speichert die Einstellungen für WebP und EXIF wieder.

## [4.2.12] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Geändert
- Mail-Warteschlange: Die Wartezeit zwischen Versuchen verdoppelt sich je Versuch, höchstens auf einen Tag.
- Übersetzungen: Sprachkataloge kommen aus dem Cache, statt bei jeder Anfrage YAML zu parsen. Das spart rund 45 ms je Seite.
- Benutzer: Rechte je Rolle werden pro Anfrage gemerkt, die Benutzerliste lädt ohne N+1-Abfragen (44 statt 162 Abfragen).
- Mediathek: Der Ordnerbaum öffnet nicht mehr jede Datei, Verwendungstitel kommen aus einer Abfrage (29 statt 247 Abfragen).
- Datenbank: Neue Indizes für die Startseite „Beliebt“, die Admin-Listen für Beiträge, Benutzer und Formulare sowie den Benutzerzähler. „Heute“ wird als Zeitbereich statt mit `DATE()` abgefragt.
- Performance: Versionsstände kommen aus dem Options-Cache; Bestellungen, Passkeys und Newsletter prüfen ihre Tabellen nur einmal je Codestand statt bei jedem Seitenaufruf. Das spart 3 bis 4 Abfragen je Seite, im Adminbereich 10.
- Standard-Theme: Kategorie-Zahlen kommen aus dem Übersichts-Cache.

### Entfernt
- Backup: `BackupService::emailDatabaseBackup()` ist entfernt. Die Methode verschickte den Datenbank-Dump unverschlüsselt per Mail, bei aktiver Warteschlange wurde die Sicherung vor dem Versand gelöscht.

### Behoben
- Community: Seiten, Weiter-Links und Dauerlinks hinter Position 5.000 eines Themas lieferten 404.
- Mail-Warteschlange: Ist der Mail-Server nicht erreichbar, bricht der Durchlauf nach dem ersten Job ab. Vorher wartete der Cron-Lauf bei jedem Job bis zum SMTP-Timeout (15 s) und hielt die Cron-Sperre.
- Cache: Der Datei-Cache schreibt atomar; unter Last gibt es keine falschen HMAC-Alarme mehr.
- Webhooks: Eine Zustellung wird vor dem Senden übernommen. „Test senden“ und Cron senden nicht mehr doppelt.

### Sicherheit
- Kommentare: AntiSpam ist ab Werk eingeschaltet, auch wenn die Einstellungen nie gespeichert wurden. Ein gespeichertes „aus“ bleibt erhalten.
- Kommentare: Die Mindestzeit zählt nur noch mit der signierten Startzeit aus dem Formular; fehlt sie, wird der Kommentar abgewiesen. Vorher reichte eine vom Bot mitgeschickte Startzeit.
- Kommentare: Das Lockfeld war im Standard-Theme sichtbar. Ein zweites Lockfeld `url` fängt Bots, die das Website-Feld ausfüllen.
- Kommentare: „Als Spam markieren“ sperrt Absenderadresse (180 Tage) und IP (14 Tage) für neue Kommentare. Blacklist-Domains treffen auch verlinkte Hosts samt Subdomains, Links ab `www.` zählen zum Linklimit.
- **Achtung:** Eigene Themes müssen das Feld `comment_started_at` signiert ausgeben (`FormSpamGuard::timestampToken('comment-post|<id>')`), sonst werden Kommentare abgewiesen.
- PDF: Die öffentliche PDF-Ansicht erzeugt höchstens zwei PDFs gleichzeitig, sonst antwortet sie mit 503 und `Retry-After`. Inhalte über 300 KB gehen nicht mehr durch Dompdf, erzeugte PDFs kommen aus dem Cache.

## [4.2.11] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Hinzugefügt
- Community: Bilder eigener Anhänge erscheinen im visuellen Editor; Hochladen, „Einfügen“ und „Verwerfen“ wirken dort direkt. Fremde Bilder entfallen, Anhänge ohne Leserecht halten den Text in der Markdown-Ansicht.

### Geändert
- Community: Umfragen sind seit 4.2.0 nur vorbereitet (Tabellen, Rechte, Export, Löschung); Anlegen, Abstimmen und Anzeigen fehlen noch. Die Rechte „Umfrage“ und „Abstimmen“ sind in der Rechte-Matrix entsprechend gekennzeichnet.
- Community: Die Admin-Übersicht liest die Forenzähler, statt alle Beiträge zu zählen (bei 500.000 Beiträgen rund 1.500 statt 494.000 Lesezugriffe).
- Community: Die Moderationsansicht lädt nicht veröffentlichte Beiträge einer Seite in einer Sammelabfrage.

### Behoben
- Community: Antworten und neue Themen endeten mit 422, obwohl der Beitrag gespeichert war. Ursache war ein `CREATE TABLE` in der offenen Schreibtransaktion, das die Sperren gegen gleichzeitiges Schreiben aufhob; in offenen Transaktionen läuft kein DDL mehr.
- Community: Benachrichtigungen, Auto-Abo, Mail-Zustellung, Suchindex, Sitemap-Einträge, Neu-Rendern und Mediathek-Erkennung des Forums waren nicht angebunden. Bisher entstand keine Benachrichtigung, und Gäste hatten keinen Suchindex.
- Community: Der Abmeldelink in Community-Mails funktioniert (mit Rückfrage, One-Click nach RFC 8058).
- Community: Forum-Abos verschicken nach einem Seitenbesuch wieder Mails. Der Lesestand wird höchstens alle 5 Minuten je Mitglied geschrieben.
- Community: Mittlere Seiten von Themen mit mehr als 10.000 Beiträgen lieferten 404.
- Community: Das Schreibformular setzt alle dokumentierten Vorlagenvariablen in jedem Modus, Theme-Overrides erzeugen keine Warnungen. Beitragskopf, Aktionsleiste und Listen halten gegen globale Theme-Regeln (in `cms-default` war die Aktionsleiste schwarz).

### Sicherheit
- Community: Die Datenauskunft gibt Moderatoren keine Vorfassungen fremder Beiträge mehr heraus. Sie enthält dafür die Vorfassungen eigener, moderierter Beiträge; Bearbeitungen fremder Beiträge erscheinen nur als `edits_on_other_posts` ohne Text.
- Community: „Neues Thema“ verrät Gästen nicht mehr, ob ein privates oder verborgenes Forum existiert (404 statt 401).
- Community: Das Bearbeitungsformular zeigt Moderatoren keine Zitate aus Foren, die sie nicht lesen dürfen. Solche Beiträge bearbeiten nur Autor und Leseberechtigte.

## [4.2.10] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Geändert
- Community: Forenliste, erster ungelesener Beitrag und Kandidatensuche geben ihren Index vor, die Listen „aktiv“ und „unbeantwortet“ lesen in zwei Schritten. Blättern liest auf MySQL 8.0 und MariaDB nur noch die angezeigte Seite.
- Community: Die Empfänger eines Abos werden auch unter MySQL 8.0 über ihren Index gelesen (höchstens 220 statt 9486 Zeilen bei Folgeseiten).

### Behoben
- Rechnungen: Gleichzeitige Rechnungen fielen durch einen Deadlock im Nummernkreis aus. Die Zeile des Kreises entsteht jetzt vor der Transaktion.
- Zahlungen: Der erste Beleg eines Nummernkreises im Webhook sperrt per Upsert. Ein Deadlock in einem Folgeschritt endet als Fehler mit Wiederholung statt als verarbeitete Zahlung mit offener Bestellung.
- Community: Bei einem Deadlock während der Löschung eines Mitglieds blieb ein halb anonymisiertes Konto zurück. Die Löschung wiederholt jetzt Anweisungen, sperrt nur die betroffenen Zeilen und bucht Reaktionen nur einmal zurück.
- Community: Erledigen von Meldungen sperrt auf MySQL 8.0 nur die gewählten Meldungen, neue Meldungen müssen nicht mehr warten.
- Community: Sperrten mehrere Moderatoren dasselbe Mitglied gleichzeitig über einen Sekundenwechsel hinweg, entstanden zwei Sperren mit doppelter Benachrichtigung.
- Datenbank: Die Zeitzone der Sitzung folgt einer Zeitumstellung während der Laufzeit. Zonen über +13:00 nutzen die benannte Zone oder den nächsten zulässigen Versatz.
- Datenbank: Nach `wait_timeout` oder einem Verbindungsabbruch baut das CMS die Verbindung außerhalb von Transaktionen neu auf (Cron, Warteschlange).

## [4.2.9] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Hinzugefügt
- Updates: Core-Update-Pakete können mit Ed25519 signiert werden. Die Signatur wird vor dem Entpacken gegen Vertrauensanker geprüft (ergänzbar per `CMS_UPDATE_TRUST_ANCHORS`) und in Vorabprüfung und Audit-Log angezeigt.
- Updates: `CMS_UPDATE_SIGNATURE_MODE` steuert die Prüfung (`enforce`, `warn`, `off`). Ohne Vertrauensanker verhält sich das Update wie in 4.2.0 und zeigt einen Hinweis.

### Behoben
- Updates: Ein gescheitertes Core-Update hinterließ eine leere Wartungssperre, die Seite stand dann 60 Minuten auf 503.
- Updates: Jeder Eintrag des entpackten Pakets wird auf Größe und CRC32 geprüft. Ein voller Datenträger oder ein beschädigter Eintrag bricht vor dem Austausch ab; vorher wurde eine leere Datei „erfolgreich“ installiert.
- Updates: Der Rollback verwirft nur kopierte Einstiegsdateien und entfernt das leere Rollback-Verzeichnis. Die falsche Meldung „nicht vollständig zurückgerollt“ entfällt.
- Datenbank: Gescheiterte Migrationsschritte werden in `db_migration_failures` festgehalten. Integritätsprüfung und Datenbank-Update melden sie, das Update bleibt ausstehend.

## [4.2.8] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Geändert
- Zahlungen: Ereignisse tragen `test_mode`, der Hook `cms_subscription_renewed` erhält das zusätzliche Argument `$testMode`.

### Behoben
- Mitgliederbereich: „Nächste Verlängerung“ zeigte das Datum ein bis zwei Stunden zu früh, weil `current_period_end` (UTC) nicht in Ortszeit umgerechnet wurde.
- Zahlungen: Gleichzeitige Anbieter-Ereignisse setzten bezahlte Bestellungen zurück oder verbuchten Erstattungen doppelt. Die Wechsel nach `failed`, `cancelled` und `refunded` laufen jetzt als bedingtes Update.
- Rechnungen: Zahlungen und Verlängerungen im Testmodus erzeugen keine automatische Rechnung mehr und verbrauchen keine Nummer im Rechnungskreis.

## [4.2.7] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Sicherheit
- Installer: `config/app.php` (Datenbankpasswort, `AUTH_KEY`, `SECURE_AUTH_KEY`, `JWT_SECRET`) und die Sicherungskopie `config/app.backup-*.php` entstanden bei üblicher Umask mit 0644 und waren für alle Konten des Servers lesbar. Beide Dateien erhalten jetzt vor dem Schreiben 0640.

## [4.2.6] - 2026-12-08

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Behoben
- Medien: Eine WebP-Begleitdatei überschrieb ein gleichnamiges WebP-Original. Liegt im Ordner schon ein JPEG, PNG, GIF oder WebP mit demselben Namen, bekommt der Upload einen neuen Namen (`urlaub.jpg` neben `urlaub.webp` wird zu `urlaub-1.jpg`).
- Backup: Die Offsite-Aufbewahrung richtet sich nach dem Zeitpunkt im Backup-Namen. Ein nachgeholtes älteres Backup löscht nicht mehr das neueste.

### Sicherheit
- Medien: Rasterbilder wurden ohne Grenze der Pixelzahl dekodiert; ein 420 KB großes PNG mit 12 000 × 12 000 Pixeln belegte 993 MB. Uploads über 50 Megapixel werden abgelehnt (änderbar über `CMS_MAX_IMAGE_PIXELS`), alle Bild-Lader prüfen den Dateikopf vor dem Dekodieren.
- Medien: Uploads von Mitgliedern über `/api/upload` haben ein Speicherkontingent (`CMS_MEMBER_UPLOAD_QUOTA_MB`, Standard 200 MB). Vorher wurden beliebig viele Dateien angenommen.

## [4.2.5] - 2026-11-23

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Behoben
- Medien: `uploads/.htaccess` wird mit 0644 geschrieben. Mit 0640 beantwortete Apache unter PHP-FPM jede Upload-Datei mit 403.
- API: `.htaccess` reicht den Kopf `Authorization` an PHP-FPM weiter. Bearer-Token der REST-API funktionieren jetzt auch unter Apache mit PHP-FPM.
- Apache: Upload-Bilder senden nur noch einen `Cache-Control`-Kopf mit der eingestellten Laufzeit.
- Apache: Im Debug-Modus erzwingt `.htaccess` keine Fallback-CSP ohne Nonce mehr neben der Report-Only-CSP des Core.

### Sicherheit
- Apache: `X-Frame-Options` und `Referrer-Policy` aus `.htaccess` überschrieben die Werte, die der Core je Route bewusst anders setzt. Beide stehen jetzt auf `setifempty` wie CSP und HSTS und ergänzen nur Antworten ohne diesen Header.
- Header: Die `Permissions-Policy` des Core enthält jetzt auch `payment=()` und deckt sich mit dem Fallback in `.htaccess`.
- Header: Öffentliche Rasterbilder unter `uploads/` und über `/media-file` senden `Cross-Origin-Resource-Policy: cross-origin` (für Newsletter und Webmail), alles andere bleibt `same-site`. `.htaccess` überschreibt diesen Wert des Core nicht mehr.

## [4.2.4] - 2026-11-23

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Sicherheit
- Admin: Der Leerzustand von Tabellen setzte den Text einer `colspan`-Zelle per `innerHTML` wieder ein, darin enthaltene spitze Klammern wären als HTML ausgewertet worden. Die Beschriftung wird jetzt per `textContent` gesetzt.
- Newsletter: Die öffentliche Webansicht einer Kampagne (`/newsletter/issue/<id>`) gab das HTML ungefiltert aus, bereinigt wurde nur beim Speichern im Admin. Sie bereinigt jetzt bei jeder Ausgabe wie Beiträge und Seiten.

## [4.2.3] - 2026-11-23

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Sicherheit
- HTTP-Client: Die Prüfung auf nicht öffentliche Zieladressen (genutzt von Feeds, Update und Webhooks) ließ in IPv6 eingebettete IPv4-Adressen in Hex-Schreibweise (`::7f00:1`, `::ffff:0:7f00:1`, `2002:7f00:1::`) und Multicast durch. Eingebettete Adressen werden jetzt entpackt und erneut geprüft.

## [4.2.2] - 2026-11-23

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Sicherheit
- Rollen: Beim Löschen einer Rolle sind `admin` und `moderator` als Ersatzrolle nicht mehr erlaubt, auch serverseitig. Vorher konnte das Löschen still eine ganze Gruppe zu Administratoren oder Moderatoren machen.
- Rollen: `cms_role_renamed` und `cms_role_deleted` rufen jeden Listener einzeln abgesichert auf. Ein fehlerhaftes Plugin ließ sonst Forenrechte am alten Rollennamen stehen, die eine neue gleichnamige Rolle erbte.

## [4.2.1] - 2026-11-23

Ausgeliefert mit 4.2.21 am 2026-12-13.

### Behoben
- Anmeldung: Ein Rollenwechsel erneuert die Sitzungs-ID und beendet Sitzungen, die für die neue Rolle zu alt sind.
- Passkey: Die Anmeldung per Passkey auf der Anmeldeseite des CMS funktioniert wieder.
- LDAP: StartTLS und ldaps wurden der gebündelten LdapRecord-Fassung falsch zugeordnet; die Verbindung funktioniert wieder.
- Registrierung: Bei einem Wettlauf um dieselbe Adresse kommt dieselbe Antwort wie bei einer bereits belegten Adresse.

### Sicherheit
- Anmeldung: Passwort-Hashes mit veralteten Kosten werden beim Login erneuert, erst nach bestandener MFA und Statusprüfung. Ein gleichzeitiger Passwortwechsel wird nicht überschrieben; der neue Hash beendet die übrigen Sitzungen und API-Tokens des Kontos.
- Anmeldung: Kann der Verbrauch eines TOTP-Codes nicht gespeichert werden, gilt der Code als abgelehnt. Vorher war die Anmeldung dann ohne Schutz gegen Wiederverwendung möglich.
- Anmeldung: Die IP-Grenze für Passwort-Login und erneute Anmeldung hält auch bei gleichzeitigen Anfragen.
- Passkey: Der Origin der WebAuthn-Antwort muss genau der Website entsprechen.
- LDAP: Der Abgleich ordnet über die E-Mail-Adresse keine privilegierten oder bereits anders zugeordneten Konten mehr zu.
- E-Mail-Änderung: Der Bestätigungslink gilt nur für die Adresse, an die er geschickt wurde.

## [4.2.0] - 2026-11-23

Feature-Release mit dem neuen Kernmodul Community, einem Forum mit Kategorien, Themen, Antworten, Reaktionen, Abos und Rängen. Dazu kommen ein lokales Captcha ohne Drittanbieter, die Systemrolle Moderator und Verbesserungen bei Bildern (Metadaten, Ausrichtung, Transparenz) und Slugs.

Das Update hebt das Datenbankschema auf v27 (neue Community-Tabellen, Erweiterungen an `notifications`). Die Community ist nach dem Update ausgeschaltet. **Achtung:** Gibt es bereits eine Rolle `moderator`, erhält sie beim Update zusätzlich die Standardrechte der neuen Systemrolle; ausdrücklich entzogene Rechte bleiben entzogen.

### Hinzugefügt
- Community: Neues abschaltbares Kernmodul `community` mit Kategorien, Foren, Unterforen, Themen, Antworten und Lösungsmarkierungen für Fragen. Ab Werk ausgeschaltet.
- Community: Kategorien und Foren werden unter `/admin/community-structure` verwaltet, die Reihenfolge per Drag & Drop oder Pfeiltasten. Leere Einheiten lassen sich löschen.
- Community: Öffentliche Ansichten unter `/forum` (englisch unter `/en/forum/`) mit Dauerlinks, den Listen „neu“, „aktiv“ und „unbeantwortet“ und „Alles als gelesen markieren“. Geänderte Slugs leiten per 301 weiter.
- Community: Volltextsuche im Forum über einen eigenen TNT-Suchindex.
- Community: Schreibformular mit lokalem SunEditor (Umschaltung visuell und Markdown), Live-Vorschau, Zitieren sowie Entwürfen im Browser und auf dem Server.
- Community: Datei- und Bildanhänge werden außerhalb des Webroots gespeichert und mit CSP-Sandbox ausgeliefert.
- Community: Beiträge werden als CommonMark/GFM dargestellt. Dazu kommen Reaktionen, Themen-Abos, Ränge und Benachrichtigungen über die Mail-Warteschlange.
- Community: Öffentliche Mitgliederprofile unter `/forum/mitglieder/{id}` mit Signatur (höchstens 300 Zeichen, mit Wortfilter).
- Mitgliederbereich: Unter `/member/plugin/community` finden Mitglieder ihre Themen, Antworten und Abos, stellen Benachrichtigungen ein und moderieren, wenn sie das Recht dazu haben.
- Community: Admin-Seiten für Übersicht, Freigabe-Warteschlange, Meldungen, Sammelaktionen für Themen, Sperren, Moderationsprotokoll, Ränge und 36 Einstellungen.
- Community: Rechte-Matrix für Rollen, Benutzergruppen und Vertrauensstufen mit sechs neuen Rechten `community.*`.
- Papierkorb: Gelöschte Themen erscheinen für Administratoren unter `/admin/trash`. Wiederherstellen korrigiert die Zähler, endgültiges Löschen entfernt auch Suchindex-Einträge und Dateien.
- Community: Indexierbare Seiten erhalten eine Meta-Beschreibung, Themenseiten strukturierte Daten (`DiscussionForumPosting` bzw. `QAPage`). Die Oberfläche ist auf Deutsch und Englisch übersetzt (368 neue Sprachschlüssel).
- Community: Löschfristen für IP-Hashes, Logs und Entwürfe, Datenauskunft als JSON mit Verwaltung der Exportdateien im Admin und wählbarer Löschmodus für Konten (`erase_mode`: anonymisieren oder Beiträge leeren).
- Rechtstexte: Die Datenschutzerklärung erhält automatisch den Abschnitt „8a. Forum (Community)“.
- Rollen: Neue Systemrolle `moderator` mit Mitgliedsrechten plus `community.moderate`, ohne Zugang zu `/admin`. Die Rolle lässt sich nicht löschen.
- Captcha: Lokales Captcha ohne Drittanbieter mit Proof-of-Work (Web Crypto), selbst gezeichnetem Bild-Captcha und einer Rechenaufgabe als barrierefreiem Ersatz. Es schützt die Community, Formulare ab Stufe „hoch“ und optional die Registrierung (`register_captcha`).
- Hooks: Neue Hooks `cms_community_topic_*`, `cms_community_post_*`, `cms_community_can`, `cms_role_renamed` und `cms_role_deleted`. `Hooks::doActionIsolated()` führt Callbacks einzeln abgesichert aus.

### Geändert
- Weiterleitungen: `/admin/redirect-manager` zeigt höchstens 250 Regeln je Seite, ist ohne JavaScript bedienbar und lädt nicht mehr im Hintergrund nach. Treffer ändern `updated_at` nicht mehr, die Reihenfolge bleibt auch unter Last stabil.
- Hooks: `user_role_changed` wird in weiteren Fällen ausgelöst.
- Zahlungen: Abos und Bestellungen speichern Zeitpunkte einheitlich in Ortszeit statt in UTC.
- Community: Ein Cache je Anfrage, vorgeladene Beitragsseiten und Sammelabfragen senken die Abfragen im Mitgliederbereich von bis zu 54 auf 5 bis 23. Große Foren blättern zweistufig (rund 53 statt über 6.000 Lesezugriffe).

### Behoben
- Bestellungen: Bestellnummern werden über eine vorläufige Zufallsnummer vergeben statt über einen zwischengespeicherten `AUTO_INCREMENT`-Wert. Kollisionen und stille Abbrüche unter MySQL 8 entfallen.
- Medien: Alle 8 EXIF-Ausrichtungen von JPEG-Fotos werden beim Neukodieren, bei Thumbnails, WebP und AVIF berücksichtigt. Neu kodierte PNG-Dateien behalten ihren Alphakanal.
- Slugs: Umlaute werden umgeschrieben (`ä` zu `ae`, `ß` zu `ss`), ebenso Akzente und Sonderzeichen wie `ł`, `ø`, `æ` und `œ`. Das gilt auch beim Kopieren von Inhalten in eine andere Sprache.
- Datenbank: Das Datenbank-Update prüft auch Indizes und Spaltendefinitionen und meldet bei Fehlern keinen Erfolg mehr.
- Datenbank: Neue Indizes für unbeantwortete und gelöste Community-Themen vermeiden Filesorts. `notifications.group_key` nutzt die einheitliche Kollation `utf8mb4_unicode_ci`.
- Community: Verschachtelte Zitat-Marker werden entschärft, Transaktionen nutzen Savepoints ohne Wiederholung bei Lock-Timeout. Lokale Entwürfe (`cc-draft:*`) werden nach 30 Tagen entfernt.
- Community: Reaktionen haben vollständige `aria-label`-Texte, doppelte `main`-Landmarks sind entfernt. Kontraste im hellen und dunklen Modus, unterstrichene Links im Beitragstext, Suchfeld bei 320 px, Fokus-Rückgabe nach Dialogen und Klickflächen ab 28 px sind korrigiert.

### Sicherheit
- Community: Jeder Schreibweg prüft Rechte und Inhalte (Wortfilter, Host-Sperrliste, Antispam, Dubletten, Link- und Bildlimits, IP-Hash). Die JSON-API unter `/forum/api/` verlangt CSRF- und einmalige `form_guard`-Tokens.
- Rollen: `moderator` und Rollen mit Moderationsrechten sind für die Selbstregistrierung, die automatische E-Mail-Verknüpfung mit Entra ID und als SSO-Standardrolle gesperrt.
- Checkout: Eingaben werden auf ihren Typ geprüft, Arrays statt Zeichenketten werden abgewiesen.
- Medien: Mit `strip_exif` entfernt das CMS EXIF-, GPS-, XMP- und IPTC-Daten auch bei Uploads, die das Original behalten (Mediathek, Editor.js). Das geschieht ohne Neukodierung; 16-Bit-Farbtiefe, ICC-Profil und Ausrichtung bleiben erhalten.

## [4.1.9] - 2026-11-17

### Behoben
- Abos: Nicht gekündigte Abos mit wiederkehrender Zahlung beim Anbieter behalten den Zugang bis zu `grace_period_days` Tage über das Laufzeitende hinaus, bis die Verlängerung eintrifft. Gekündigte, erstattete, per Rechnung bezahlte und manuell zugewiesene Abos enden mit ihrer Laufzeit.
- Mitgliederbereich: Unter „Abo“ steht „Nächste Verlängerung“ nur noch bei Verlängerung über den Zahlungsanbieter, sonst „Läuft bis“. Die Kulanzzeit wird nur genannt, wo sie greift.
- Editor: In den Editoren der Wissensdatenbank und der Hub-Sites fehlt der Block „Vorlagen“ jetzt in der Auswahl, weil dort keine Verwendung erfasst wird. Bereits eingefügte Blöcke bleiben erhalten und werden weiter ausgegeben.
- Redaktion: Zieht jemand eine Einreichung zurück, erhalten die Prüfenden eine Benachrichtigung in der App und per Mail. Neuer Hook `cms_content_withdrawn`.
- Zahlungen: Das Mollie-Abo entsteht erst nach Abschluss der Transaktion der Erstzahlung. Ein Rollback mit anschließender Wiederholung legt kein zweites Abo beim Anbieter mehr an.
- Zahlungen: Eine fehlgeschlagene Verlängerung meldet in `cms_payment_failed` und im Webhook `order.failed` die letzte Bestellung des Abos statt 0.
- Zahlungen: Folgebestellungen übernehmen die Daten der letzten bezahlten Bestellung. Fehlt eine solche Vorlage, entstehen weder Bestellung noch Rechnung; das Log (Kanal `payments`) warnt und der Hook `cms_subscription_renewal_unbilled` wird ausgelöst.
- Plugin cms-importer: „Zurücksetzen“ löscht auch die abhängigen Daten der Beiträge und Seiten (Medienverwendung, Vorlagen-Nutzung, Freigabeverlauf, Vorschau-Links, Kategorien, Revisionen, Kommentare) und verwirft Cache und gespeicherte Sitemaps. Neuer Hook `cms_importer_content_reset`.

## [4.1.8] - 2026-11-15

### Behoben
- Feeds: Eine Aufbewahrung von 1 bis 6 Tagen wird auf 7 Tage angehoben, weil sonst Artikel im wöchentlichen Digest fehlten. 0 bedeutet weiterhin „nie löschen“.

## [4.1.7] - 2026-11-15

### Hinzugefügt
- Mitgliederbereich: Abos lassen sich unter „Abo“ mit Bestätigung kündigen. Stripe kündigt zum Periodenende, Mollie beendet die Verlängerung; der Zugang bleibt bis zum Ende der bezahlten Periode. Hook `cms_subscription_cancelled_by_member`.

### Behoben
- Zahlungen: Vollständige Erstattungen und Rückbuchungen bei Stripe und Mollie werden erkannt. Die Bestellung wird `refunded`, die Rechnung erhält eine Stornorechnung, das Abo endet sofort, auch beim Anbieter. Teilerstattungen ändern den Status nicht. Neuer Hook `cms_payment_refunded`.
- Zahlungen: Beim Zuweisen eines neuen Pakets wird das wiederkehrende Abo des alten Pakets beim Anbieter beendet. Bisher lief es weiter, eine doppelte Abbuchung war möglich.

## [4.1.6] - 2026-11-15

### Geändert
- Rollen: Die Seiten „Zahlungen“, „Rechnungen“, „EditorJS Block Vorlagen“ und „Webhooks“ lassen sich über ihre Capability (`payments.manage`, `invoices.view`, `blocks.reusable`, `webhooks.manage`) auch Rollen ohne Admin-Status freigeben. Alle übrigen Admin-Seiten verlangen weiter die Rolle admin; Redakteure erreichen jetzt die Block-Vorlagen.
- Medien: AVIF-Fassungen entstehen nach dem Senden der Antwort, wo der Server das erlaubt (FPM, LiteSpeed). Uploads werden schneller abgeschlossen; Thumbnails und WebP entstehen weiter sofort.
- Plugin cms-importer: Bilder werden mit 10 s Timeout und einem Zeitbudget von 120 s je Lauf geladen (Filter `cms_importer_image_budget_seconds`), gestörte Hosts übersprungen. Nicht geladene Bilder bleiben extern verlinkt und werden im Ergebnis genannt.

### Behoben
- Medien: Beim Umbenennen und Verschieben wandern Bildgrößen sowie WebP- und AVIF-Fassungen mit. Dateien, die in Inhalten verwendet werden, lassen sich nicht mehr umbenennen oder verschieben; bisher zeigten die Inhalte danach auf 404.
- Medien: Der AVIF-Neuaufbau überspringt Bilder, die den Speicher sprengen würden, und hängt nach einem Abbruch nicht mehr am selben Bild. Wissensdatenbank-Einträge erscheinen im Verwendungsnachweis, Theme-Reset und Theme-Wechsel indizieren neu.

## [4.1.5] - 2026-11-15

### Geändert
- Monitoring: Monitor-Seiten rufen die eigene Website nicht mehr bei jedem Aufruf ab. Antwortzeit und Health-Check kommen aus dem Cache (10 Minuten) oder dem stündlichen Cron; „Jetzt messen“ misst frisch mit 2 s Verbindungs-Timeout.
- Updates: Update-Prüfungen für Plugins, Themes und Core werden 6 Stunden zwischengespeichert, Fehlschläge 15 Minuten.
- Frontend: Anonyme Besucher erhalten für das Kommentarformular ein signiertes Token ohne Session (24 Stunden gültig, an den Beitrag gebunden). Beitragsseiten starten keine Session mehr und sind wieder öffentlich cachebar.
- Frontend: Seiten laden schneller. DOMPurify lädt per `defer`, PhotoSwipe nur bei passenden Bildern, `fetchpriority=high` erhält nur das wichtigste Bild, Inhaltsbilder tragen `width`/`height` und ein `srcset` aus den vorhandenen Größen.
- Admin: Der Menü-Editor schreibt die Menüs nur noch bei Abweichungen neu statt bei jedem Aufruf. Schema-Prüfungen der Beitrags- und Seitenmodule laufen einmal statt bei jedem Request, Diagnose, Kategorien, Profilfelder und Einstellungen brauchen weniger Abfragen.
- Login: Nach Fehlversuchen blockiert der Server nicht mehr per `sleep()` bis zu 30 s. Die Wartezeit wird als Freigabezeitpunkt in der Session vermerkt, Konten lassen sich so nicht aussperren.
- Mail: Bestellbestätigungen laufen über die Mail-Warteschlange, SMTP hat einen Timeout. Transaktionsmails wie der Passwort-Reset gehen vor Newsletter und Digests hinaus.
- Löschfristen: Neue Fristen für `mail_queue` (30 Tage), `mail_log` (90 Tage) und `feature_usage` (180 Tage). Seitenrevisionen sind auf 30 je Seite begrenzt.
- Backups: Das Datenbank-Backup streamt die Tabellen, statt sie ganz in den Speicher zu laden. Der Web-Cron hat ein Zeitbudget und eine eigene Sperre für die Mail-Warteschlange.
- Sitemaps: Das Sitemap-Bundle wird mit Sperre und atomar geschrieben, EN-Sitemaps brauchen keine Abfrage je Eintrag mehr. IndexNow blockiert das Speichern nicht mehr.

### Behoben
- Cache: Speichern und „Datei-Cache leeren“ leeren nur noch die Inhalts-Caches, nicht mehr Schema-Flags, Update-Sperre oder fremde APCu-Schlüssel. Bisher lief danach jedes Mal der volle Schema-Abgleich.
- Cache: ETag und Last-Modified hängen an einer seitenweiten Inhaltsversion, es gibt kein 304 mit veralteten Menüs oder Einstellungen mehr. Feed-304 funktioniert hinter Kompression, `uploads/` wird nicht mehr als `immutable` ausgeliefert.
- Medien: Der Neuaufbau von Thumbnails und AVIF endete still nach 5 000 Bildern und läuft jetzt über den ganzen Bestand.

## [4.1.4] - 2026-11-15

### Geändert
- Plugin-API: `PageManager::deletePage()` verschiebt Seiten in den Papierkorb, statt sie direkt zu löschen.

### Entfernt
- SEO: Schalter ohne Funktion sind entfernt: FAQ/HowTo/Review/Event, Pinterest Rich Pins, das doppelte „Breadcrumbs aktiv“ und „Bild-Alt-Texte verpflichtend“.
- Einstellungen: Das nie ausgegebene Feld „Google Analytics / Tag Manager ID“ ist entfernt. Tracking-IDs werden unter „SEO › Analytics“ gepflegt.

### Behoben
- SEO: „Archive/Tags noindex“, „Pagination-SEO“, „Weiterleitung bei Slug-Änderung“, „Self-referencing Canonical“ und „Person / Author“ wirken jetzt.
- Editor: Die Editorbreite für Seiten wirkt. Der Prüfpunkt „Downloads“ gilt auch bei Sammel-Veröffentlichung, beim Wiederherstellen und im Redaktionskalender.
- Editor: Autosave legt keine Slug-Weiterleitungen mehr an. Schlagwörter in Beiträgen und Revisionen wurden bei 500 Zeichen abgeschnitten; die Spalten sind jetzt `TEXT`.
- Formulare: Das Rechen-Captcha scheiterte bei der ersten Absendung jedes neuen Besuchers.
- Sitemaps: EN-Sitemaps beachten `noindex` und fremde Canonicals, die Bild-Sitemap nimmt das Beitragsbild, wenn kein OG-Bild gesetzt ist. Geänderte Sitemap-Einstellungen und live gegangene geplante Beiträge erneuern die gespeicherten Sitemaps.
- Einstellungen: „Beiträge pro Seite“ gilt für Blog sowie Kategorie-, Schlagwort- und Autorenarchiv.
- Admin: „Marketplace anzeigen“ aus sperrt auch die Marketplace-Seiten und blendet die Buttons aus. „Design-Einstellungen“ führt zum Theme-Editor, Zahlungen und Rechnungen prüfen das zugehörige Kernmodul.
- DSGVO: Ein Löschantrag entfernt auch Feed-Digests und das Feed-Abo der Adresse.
- OPcache: Ausschlüsse gelten relativ zur Installation. Bisher wärmte eine Installation in einem Pfad mit `/test/` nichts vor.
- PHP 8.5: Die gebündelten Bibliotheken `melbahja/seo` und `lbuchs/webauthn` rufen kein veraltetes `curl_close()` mehr auf.

### Sicherheit
- Beiträge: „DE → EN kopieren“ prüft den Besitz des Beitrags und verlangt Schreibrecht. Ohne Veröffentlichungsrecht bleiben Termin und Status eines geplanten Beitrags beim Speichern unverändert.

## [4.1.3] - 2026-11-15

### Behoben
- Updates: Update-Prüfung, Doku-Abgleich und Changelog-Link nutzen die neue Repository-Adresse `PS-PhinIT/365CMS.DE`. Die Abrufe an die alte Adresse schlugen fehl, weil der HTTP-Client keinen Weiterleitungen folgt; ein gespeicherter Altwert wird umgestellt.
- Redaktion: „Freigeben“ prüft die Veröffentlichungs-Checkliste, Einreichen den Zustandswechsel. Beim Einschalten von „Veröffentlichung braucht eine zweite Person“ warnt das CMS, wenn weniger als zwei Konten veröffentlichen dürfen.
- Redaktion: Vorschau-Links gibt es nur noch für nicht öffentliche Inhalte. Die Sammelaktion „Entwurf“ erscheint im Verlauf, das Zurückstufen durch Ablauf meldet den Statuswechsel.
- Block-Vorlagen: Mehr als drei Ebenen werden schon beim Speichern abgelehnt, statt im Frontend still zu fehlen. Das Löschen einer Vorlage aktualisiert auch mittelbar verknüpfte Inhalte.
- Ablaufdaten: Ein abgelaufener und wieder veröffentlichter Inhalt läuft erneut ab. Die Einstellung „410 Gone“ gilt auch für Wissensdatenbank-Einträge.
- Medien: Der Papierkorb nimmt AVIF-Fassungen mit, die bisher öffentlich liegen blieben. `<picture>` gibt keine Fassung aus, die älter als das Original ist, und GIFs behalten ihre Animation.
- Medien: Ohne gespeichertes Ergebnis wird die AVIF-Unterstützung einmal geprüft, statt bis zum Speichern der Medien-Einstellungen auszufallen.
- Zahlungen: Eine Verlängerung reaktiviert kein gekündigtes Abo mehr.
- Webhooks: Fehlgeschlagene Testereignisse werden nicht wiederholt, offene Zustellungen an abgeschaltete Empfänger werden aufgegeben.
- Offsite-Backups: Uploads laufen ohne Zeitlimit, versuchen jedes Teil bis zu dreimal und halten die Grenze von 10 000 Teilen ein. Backups, die bei unvollständiger Konfiguration entstanden, werden nachgeholt.
- Papierkorb: Endgültig gelöschte Hub-Sites verlassen den Verwendungsindex der Medien, Freigabeverlauf und Vorschau-Links werden mitgelöscht. Die Seite der Barrierefreiheitserklärung lässt sich nicht endgültig löschen.
- Tabellen: Die Seite „Tabellen“ kann keine Hub-Sites mehr laden, löschen oder umwandeln.

## [4.1.2] - 2026-11-15

Hinweis für Plugin-Entwickler: Tabellen aus Installationen bis 3.5.x tragen die Standardkollation des Servers, neue Tabellen `utf8mb4_unicode_ci`. Eigene JOINs über Textspalten beider Gruppen sollten `COLLATE utf8mb4_unicode_ci` angeben, eine automatische Konvertierung gibt es nicht.

### Behoben
- Datenbank: Der erste Request nach Installation, Core-Update oder „Tabellen reparieren“ öffnete bis zu 152 Datenbankverbindungen und endete nach rund 7 s mit „Too many connections“. Er kommt jetzt mit einer Verbindung aus; 4.0.0 war nicht betroffen.
- Updates: Das Datenbank-Update prüft vor dem Setzen der Schema-Marke alle Feature-Tabellen von v25 und v26 sowie die Pflichtspalten. Fehlende Elemente stehen unter „Admin → Updates“; bisher genügte eine einzige Tabelle.
- Updates: „Datenbank-Update“ und „Tabellen reparieren“ führen die Migrationen auch bei gespeicherter Marke v26 aus und ergänzen fehlende Spalten wie `login_attempts.action` oder `mail_queue.locked_at`.

## [4.1.1] - 2026-11-15

### Behoben
- Entra ID: Nach einer Microsoft-Anmeldung ohne MFA-Nachweis und anschließender lokaler Code-Abfrage gilt die Sitzung weiter als SSO-Sitzung. Bei eingeschränkter lokaler Anmeldung wurden solche Konten bisher sofort abgemeldet und konnten sich nicht anmelden.
- Zahlungen: Interne Fehler bei der Webhook-Verarbeitung werden zurückgerollt und mit 500 beantwortet, sodass Stripe und Mollie erneut zustellen. Bisher blieb die Bestellung offen. Verlängerungen mit abweichendem Betrag oder abweichender Währung sind am Ereignis sichtbar.
- Backups: Der Schalter „Backup-Verschlüsselung“ unter „Backup-Einstellungen“ meldete immer „Keine Berechtigung“.

### Sicherheit
- Konten: Ist die lokale Anmeldung eingeschränkt, kann nur ein Admin die Verknüpfung mit Microsoft trennen. Bisher ließ sich die Sperre durch Selbst-Trennung umgehen.
- Konten: MFA-Zwang und Passwort-Ablauf gelten auch für `update.php` und `orders.php`. API-Tokens und deren Erneuerung werden abgelehnt, sobald MFA-Zwang ohne Faktor, ein abgelaufenes Passwort oder die Sperre der lokalen Anmeldung greift.
- Konten: TOTP-Codes sind für das ganze Prüffenster gesperrt, Backup-Codes und Reset-Links werden atomar eingelöst. Ein Passwort nur aus Leerzeichen umgeht die Richtlinie nicht mehr; der Installer prüft die Zeichenklassen der Standard-Richtlinie.
- Passkeys: Die Anmeldung hat ein Rate-Limit (20 Fehlversuche je IP in 15 Minuten), Challenges gelten höchstens 5 Minuten, Fehlermeldungen sind einheitlich. Die Herkunftsprüfung verlangt die exakte RP-ID oder eine Subdomain.
- Zahlungen: „Bezahlt“ wird nur noch per bedingtem Update gesetzt, ein doppelt zugestelltes Ereignis aktiviert das Abo nicht erneut.
- Offsite-Backups: Die Aufbewahrung löscht nur Backups, die die Installation selbst hochgeladen hat. Fremde Objekte unter demselben Präfix bleiben stehen.
- Redaktion: „privat → veröffentlicht“ verlangt das Freigaberecht, auch in der Sammelaktion. Termin ändern und sofort veröffentlichen im Redaktionskalender verlangen `posts.publish` bzw. `pages.publish`, Kategorien speichern und löschen nur mit `edit_all_posts` oder `manage_settings`.
- Downloads: Unbekannte Zugriffsstufen sperren den Download, statt ihn freizugeben. Der CSV-Export der Download-Statistik entschärft Formeln, die JSON-Konfiguration von Cookie-Manager, Datenanfragen und Marketplace wird mit `JSON_HEX_TAG` ausgegeben.

## [4.1.0] - 2026-11-15

Feature-Release mit Anmeldung über Microsoft Entra ID, einstellbarer Passwort-Richtlinie, MFA-Zwang je Rolle, Freigabe nach dem Vier-Augen-Prinzip, wiederverwendbaren Block-Vorlagen, AVIF-Bildern, Offsite-Backups, ausgehenden Webhooks sowie Online-Zahlung und Rechnungen für Abos.

Hinweise zum Update von 4.0.0: Das Schema steigt auf v26 (elf neue Tabellen, neue Spalten in `users` und `passkey_credentials`); die Anpassung läuft automatisch. Neue Funktionen sind ausgeschaltet oder entsprechen dem bisherigen Verhalten, neu wirkt nur die Passwort-Historie (die letzten 5 Passwörter sind gesperrt). Neue Capabilities wie `security.sso`, `backups.offsite`, `webhooks.manage`, `payments.manage` und `invoices.view` hat zunächst nur die Rolle admin. `posts.publish` und `pages.publish` werden jetzt geprüft; Redakteur und Autor erhalten sie einmalig automatisch, sofern für die Rolle noch nichts gespeichert ist. **Achtung:** Marketplace-Hosts müssen `CMS/marketplace/` vor dem Update sichern und danach zurückspielen, weil der Updater von 4.0.0 das Verzeichnis noch löscht. **Achtung:** Inhaltsbilder stehen in `<picture>` (mit `display: contents`), sobald eine WebP- oder AVIF-Fassung existiert; Theme-Regeln mit `figure > img` greifen dann nicht mehr. Plugins und Themes mit eigenen Statuslisten sollten den neuen Status `pending` als nicht öffentlich behandeln. Nach dem Update einmal unter „Medien → Medien-Werkzeuge“ den Verwendungsindex neu aufbauen.

### Hinzugefügt
- Passwort-Richtlinie: Unter „Einstellungen → Sicherheit“ einstellbar sind Mindestlänge (8 bis 128), jede Zeichenklasse einzeln, Historie (0 bis 24) und Höchstalter (0 bis 730 Tage). Sie gilt für Registrierung, Admin, Mitgliederbereich und Passwort-Reset; Umlaute zählen als Buchstaben.
- Passwort-Richtlinie: Bei abgelaufenem Passwort lässt das CMS nach dem Login nur die Passwortänderung zu. Für Entwickler gibt es den Hook `cms_password_changed` und den Filter `cms_password_policy`, der die Richtlinie nur verschärfen darf.
- MFA-Zwang je Rolle: Konten der gewählten Rollen ohne zweiten Faktor erreichen nach der Anmeldung nur die MFA-Einrichtung, die Sicherheitsseite und das Abmelden. API-Aufrufe erhalten 403 mit `mfa_setup_required`.
- MFA-Zwang: Anerkannt sind TOTP, Passkeys mit User Verification und für die laufende Sitzung eine Microsoft-Anmeldung mit MFA-Nachweis. Der letzte Faktor lässt sich bei aktivem Zwang nicht entfernen, die eigene Rolle ohne eigenen Faktor nicht wählen.
- Entra ID: Anmeldung über OpenID Connect mit PKCE, eingerichtet im neuen Tab „Einstellungen → SSO“ (Capability `security.sso`). Das Client-Secret wird nur verschlüsselt gespeichert, „Verbindung prüfen“ testet Discovery und Token-Endpunkt.
- Entra ID: Die Umleitungs-URI lautet `{SITE_URL}/cms-login/sso/entra/callback`. Nach dem Rücksprung erscheint kurz „Anmeldung wird abgeschlossen“, weil das Sitzungs-Cookie mit `SameSite=Strict` beim Rücksprung nicht mitgesendet wird.
- Entra ID: Optional verknüpft das CMS bestehende Konten, legt neue Konten an (nie mit Rolle admin) und übernimmt Rollen aus App-Rollen oder Gruppen-IDs. Mitglieder verknüpfen und trennen ihr Konto unter „Sicherheit → Microsoft-Konto“.
- Entra ID: Belegt das ID-Token einen zweiten Faktor, entfällt die lokale Code-Abfrage. Neue Hooks `cms_sso_login`, `cms_sso_user_provisioned` und `user_role_changed`.
- Anmeldung: Die Einstellung „Lokale Anmeldung (Passwort, Passkey, LDAP)“ kennt `all`, `disabled_for_linked` und `admins_only`. Lokal begonnene Sitzungen betroffener Konten enden mit der nächsten Anfrage, Admins behalten immer einen lokalen Notfallzugang.
- Medien: Uploads erzeugen auf Wunsch AVIF-Fassungen je Bildgröße (Qualität 1 bis 100, Standard 50). Sie bleiben nur, wenn sie kleiner als die WebP-Fassung sind; Bilder über 25 Megapixel werden übersprungen.
- Medien: „AVIF nachgenerieren“ unter „Medien-Werkzeuge“ ergänzt Fassungen für den Bestand. Bild-, Galerie- und Medien-Text-Blöcke geben AVIF vor WebP aus.
- Medien: Ein Verwendungsnachweis zeigt, wo eine Datei genutzt wird: in Beiträgen, Seiten, Hub-Sites, Downloads, Formularen und Theme-Einstellungen. Die Mediathek erhält Spalte und Filter „ungenutzt“, der Papierkorb warnt vor dem Löschen verwendeter Dateien.
- Redaktion: Neuer Status „Zur Prüfung“ (`pending`). Wer nicht veröffentlichen darf, reicht Beiträge und Seiten ein; Prüfende geben im Bereich „Freigabe“ frei oder geben mit Pflichtbegründung zurück.
- Redaktion: Mit „Veröffentlichung braucht eine zweite Person“ können Autor und Einreichende nicht selbst freigeben, auch nicht als Admin. Dazu kommen der Filter „Zur Prüfung“, die Dashboard-Karte „Ausstehende Prüfungen“, Badges und Benachrichtigungen per Mail.
- Redaktion: Vorschau-Links unter `/preview/<token>` zeigen Entwürfe und eingereichte Inhalte ohne Login. Sie gelten 7 Tage und lassen sich jederzeit widerrufen.
- Block-Vorlagen: Neuer Menüpunkt „EditorJS Block Vorlagen“ (Recht `blocks.reusable`). Bausteine werden einmal gepflegt und über den Block „Vorlagen“ in beliebig viele Beiträge und Seiten eingebunden; Änderungen erscheinen sofort überall.
- Block-Vorlagen: Die Verwaltung bietet Suche, „Verwendet in“ und einen Verlauf der letzten 20 Fassungen zum Wiederherstellen. Vorlagen können Vorlagen enthalten, höchstens 3 Ebenen tief.
- Ablauf und Wiedervorlage: Beiträge, Seiten und Wissensdatenbank-Einträge erhalten ein Ablaufdatum und eine Wiedervorlage (Standard 12 Monate). Abgelaufene Inhalte werden zum Entwurf oder nur markiert und liefern wahlweise 404 oder 410.
- Backups: Neue Seite „Backup-Einstellungen“ mit Offsite-Kopie auf S3-kompatible Speicher (AWS S3, Cloudflare R2, Hetzner Object Storage, MinIO). Kopiert wird nach jedem Backup, Fehlschläge holt der tägliche Cron nach (höchstens 3 Versuche).
- Backups: Offsite-Aufbewahrung nach Anzahl oder Alter. Das zuletzt erfolgreich hochgeladene Backup bleibt immer erhalten.
- Webhooks: Neue Seite „Webhooks“ (Recht `webhooks.manage`) mit Empfängern, Ereignisauswahl, Geheimnis, Testversand und Zustellprotokoll. Zugestellt wird im Cron als signiertes JSON, Wiederholungen nach 1, 5, 30, 120 und 720 Minuten.
- Abos: Online-Zahlung über Stripe und Mollie (auch PayPal), ohne Kartendaten auf dem Server und ohne SDK. Auf Wunsch verlängern sich Abos automatisch; die Schlüssel für Test und Live werden unter „Abos → Zahlungen“ getrennt gepflegt.
- Rechnungen: Rechnungen nach § 14 UStG mit lückenlosem Nummernkreis (Standard `RE-{YYYY}-{NNNNN}`), unveränderlichem PDF und Stornorechnung. Kleinunternehmer, Reverse Charge und Kleinbetragsrechnung werden unterstützt.
- Rechnungen: Sie entstehen bei Zahlungseingang und Verlängerung automatisch und gehen mit PDF per Mail hinaus. Mitglieder laden sie im Mitgliederbereich herunter; die Aufbewahrung beträgt 10 Jahre, eine DSGVO-Löschung setzt einen Sperrvermerk.
- Feeds: „Einstellungen → Feeds → Design“ steuert zusätzlich Schrift, Kartenstil, Bildformat (16:9, 3:2, 4:3, 1:1), Kopfbereich sowie Text- und Hintergrundfarbe. Die Karten haben im Raster gleiche Höhe, Feed-Seiten zeigen keine „Slug“-Zeile mehr.
- Entwickler: Neue Hooks unter anderem `cms_content_submitted`, `cms_content_approved`, `cms_content_returned`, `cms_content_expired`, `cms_reusable_block_saved`, `cms_backup_offsite_uploaded`, `cms_payment_succeeded`, `cms_invoice_created` und die Action `cms_register_media_reference_extractors`.

### Geändert
- Admin-Menü: Neue Gruppe „Bausteine“ im Profil „Klassisch“ mit Block-Vorlagen, Knowledgebase, Hub-Sites, Tabellen und Inhaltsverzeichnis. Die Gruppe „Seiten“ ist in „Beiträge“ aufgegangen, die jetzt „Inhalte“ heißt; eigene Menülayouts bleiben unverändert.
- Medien: Bild-, Galerie- und Medien-Text-Blöcke liefern vorhandene WebP- und AVIF-Fassungen über `<picture>` aus. Bisher wurden WebP-Dateien zwar erzeugt, in Inhalten aber nicht genutzt.
- Medien: Löschen in der Mediathek entfernt auch die erzeugten Größen sowie WebP- und AVIF-Fassungen. Selbst hochgeladene Dateien gleichen Namens bleiben stehen.
- Editor.js: Die öffentliche Ausgabe trägt das Layout über Klassen und `data`-Attribute statt über `style`-Attribute. Theme-Regeln, die bisher am Inline-Style scheiterten, können jetzt greifen; bei `cms-default` ändert sich nichts.
- Updates: Der Updater lässt `CMS/marketplace/` unangetastet und lehnt Update-Pakete ab, die dieses Verzeichnis mitbringen.

### Behoben
- Updates: Das Update-Paket 4.0.0 enthielt Platzhalter-Feeds des Marketplace und überschrieb damit auf 365cms.de die echten Feeds; andere Installationen konnten danach nichts mehr aus dem Marketplace installieren. Das Paket ist ohne `CMS/marketplace/` neu erstellt.
- OPcache: Nach dem Vorkompilieren kam es zu „Cannot redeclare class …“, ausgelöst durch Test-Stubs in Themes. Das Warmup überspringt Test-, Fixture- und `node_modules`-Verzeichnisse sowie Dateien mit bereits deklarierten Klassen.
- Editor.js: Die Werkzeuge Link, Bild und Anhang lösten im Editor CSP-Verstöße aus, weil ihre Bundles `new Function` aufriefen. Die lokal angepassten Bundles kommen ohne aus.
- Editor.js: Unter der Produktiv-CSP blockierte der Browser `style`-Attribute, im Editor fehlten Inhaltsbreite, Innenabstand und Mindesthöhe. Editor und öffentliche Ausgabe kommen ohne `style`-Attribute aus, nur frei gewählte Text- und Markerfarben behalten sie.
- Medien: Die Lightbox umschließt Bilder in `<picture>` als Ganzes, statt das `<img>` herauszulösen und die AVIF- und WebP-Quellen auszuhebeln.
- Editor: Der Beitragseditor bot den Block „Vorlagen“ nicht an. Er steht jetzt unter „Layout & Spezial“.
- Feeds: Die Einstellung „Spalten im Raster“ wird beachtet.
- Theme cms-default: Übersichtsseiten zeigen keine teils erfundenen Lesezeiten mehr. Im Einzelbeitrag folgt die Lesezeit der Einstellung „Lesezeit anzeigen“.

### Sicherheit
- Entra ID: ID-Tokens werden nur mit RS256 und einem Schlüssel aus dem JWKS des Tenants angenommen, `alg=none` und HS256 werden abgelehnt. Aussteller, Zielgruppe, Gültigkeit (120 s Toleranz) und `nonce` werden geprüft, jeder `state` gilt einmal und 10 Minuten.
- Entra ID: `preferred_username` und `upn` dienen nie zur Kontozuordnung. Automatisch verknüpft wird nur bei bestätigter E-Mail (`xms_edov`), erlaubter Domain und genau einem passenden Konto ohne Rolle admin, editor oder author; ein Konto wird nie still übernommen.
- Entra ID: Höchstens 20 fehlgeschlagene Rücksprünge je IP in 15 Minuten, danach 429. Rücksprünge ohne eigenen Start werden abgelehnt, ohne zu zählen; die Session-ID wird nach der Anmeldung erneuert.
- Redaktion: Das Freigaberecht wird serverseitig geprüft, auch im Autosave und in Sammelaktionen. Vorschau-Links nutzen 256-Bit-Tokens, gespeichert wird nur der Hash; ungültige und widerrufene Links liefern einheitlich 404.
- Zahlungen: Als bezahlt gilt eine Bestellung nur nach verifiziertem Webhook (Stripe-Signatur mit 300 s Toleranz, Mollie per Rückabfrage). Jedes Ereignis wird genau einmal verarbeitet, Betrag und Währung stammen aus der eigenen Bestellung.
- Offsite-Backups: Kopiert werden nur verschlüsselte Backups. Der geheime S3-Schlüssel wird verschlüsselt gespeichert und nie angezeigt, private Hosts sind nur nach ausdrücklicher Freigabe erreichbar.
- Webhooks: Erlaubt sind nur HTTPS-Ziele ohne interne Hosts oder private IPs, mit 10 s Timeout und höchstens 64 KB Antwort. Nutzdaten enthalten IDs statt personenbezogener Daten; ein 410 oder 20 Fehlschläge in Folge deaktivieren den Empfänger.

## [4.0.0] - 2026-11-12

Major-Release: Fünf bisherige Plugins sind jetzt Teil des Cores (Formulare, Newsletter, Knowledgebase, Downloads, Feed-Aggregator). Die Administration hat eine neue Seitenleiste mit Menü-Profilen und einen neuen Beitragseditor mit Checkliste und Revisionen; dazu kommen zahlreiche Sicherheitskorrekturen. Die Systemvoraussetzungen bleiben: PHP 8.4.1 oder neuer, MySQL oder MariaDB.

Hinweise zum Update von 3.5.x: **Achtung:** Beim Update von 3.5.x arbeitet noch der alte Updater und ersetzt `plugins/` und `themes/` vollständig; nachinstallierte Plugins und eigene Themes vorher sichern und danach wieder hochladen. Das Schema steigt von v23 auf v25, die Migrationen laufen beim ersten Aufruf, das Datenbank-Update unter „Updates“ hält die Version fest. Der Cron muss mindestens stündlich laufen, weil Newsletter-Versand, Suchindex, Vorschaubilder und Löschfristen daran hängen. **Achtung:** Unter Nginx muss das neue Verzeichnis `/private/` von Hand gesperrt werden (unter Apache erledigt das die `.htaccess`). Den wirksamen Schlüssel für gespeicherte Geheimnisse (`CMS_ENCRYPTION_KEY`, sonst `AUTH_KEY`/`SECURE_AUTH_KEY`) getrennt von Datenbank und Backups sichern; ohne ihn sind verschlüsselte Einstellungen, TOTP-Secrets und Backups nicht mehr lesbar. Wer `CMS_BACKUP_PATH` setzt, verschiebt vorhandene Backups vorher dorthin. **Achtung:** Nach dem Update den Cron-Token unter „Mail-Einstellungen“ neu erzeugen und in externen Cron-Aufrufen anpassen, weil ältere Audit-Log-Einträge ihn im Klartext enthalten. Bestehende Sitzungen und API-Tokens bleiben gültig.

### Hinzugefügt
- Formulare: Teil des Cores (bisher Plugin `cms-contact`) mit Baukasten für 15 Feldtypen, DE/EN, Spam-Stufen und Bestätigungsmail, Ausgabe über den Block „Formular“ und `/contact/<schlüssel>`. Eingänge lassen sich filtern und als CSV exportieren, Mitglieder sehen ihre unter „Kontaktanfragen“.
- Newsletter: Teil des Cores (bisher Plugin `cms-newsletter`) mit Abonnenten, Vorlagen, Kampagnen und Anmeldung unter `/newsletter` per Double-Opt-In. Der Cron versendet in Blöcken (Standard 50, einstellbar 5 bis 1000), jede Mail enthält die One-Click-Abmeldung nach RFC 8058.
- Knowledgebase: Teil des Cores (bisher Plugin `cms-knowledgebase`) mit Editor, Kategorien, 13 Glossar-Paketen als CSV und öffentlichen Seiten unter `/kb` und `/glossar`. Fachbegriffe in Beiträgen und Seiten werden automatisch mit Tooltip verlinkt.
- Downloads: Teil des Cores (bisher Plugin `cms-downloads`) mit Versionen, Zugriffsstufen, Statistik und dem Block „Download“ in vier Layouts. Ausgeliefert wird unter `/download/<slug>` aus dem privaten Speicher, mit Range-Anfragen und einem Abruf-Limit von 30 Abrufen je IP in 60 s.
- Feeds: Der Feed-Aggregator ist Teil des Cores (bisher Plugin `cms-feed`) mit Quellen, E-Mail-Digests, Mitglieder-Abos und OPML-Import; er ist anfangs aus. Der RSS-Feed `/feed` ist einstellbar und hat Varianten je Kategorie, Schlagwort und Sprache.
- Suche: Neue Seite „Suchindex“ mit Neuaufbau im Hintergrund und anonymer Statistik der Suchbegriffe ohne IP-Adresse. Die Seitensuche findet Treffer auch über die Grundform („Häuser“ findet „Haus“) in elf Sprachen.
- Redaktion: Neuer Redaktionskalender mit Monats- und Wochenansicht und Umplanen per Drag & Drop oder Tastatur. Neue Seiten „Letzte Änderungen“ (Zeitleiste der Bearbeitungen) und „Übersetzungen“ (Stand der englischen Fassungen, Übersetzung anlegen).
- Import und Export: Kategorien, Schlagwörter, Medien, Formulare, Seiten, Beiträge, Hub-Sites und Knowledgebase-Einträge lassen sich als ZIP austauschen. Der Import prüft Prüfsummen und zeigt eine Vorschau; Grenzen: 256 MB Upload, 50.000 Einträge, 2 GB entpackt.
- Medien: Je Datei lassen sich Urheber, Lizenz, Quelle, Credit und die Kennzeichnung „KI-generiert“ pflegen, vorbelegt aus IPTC, EXIF und XMP. Bilder zeigen eine Credit-Zeile und Schema.org-Daten; die neue Seite „Medien-Werkzeuge“ erzeugt Vorschaubilder im Hintergrund neu.
- Datenschutz: Neue Seite „Löschfristen“ mit allen automatischen Löschregeln, Probelauf und „Jetzt ausführen“. Eine neue, standardmäßig abgeschaltete Regel kürzt oder entfernt Kommentar-IP-Adressen nach einer Frist.
- Barrierefreiheit: Aus Angaben zu Konformität, Standard und bekannten Mängeln entsteht eine Barrierefreiheitserklärung auf Deutsch (`/barrierefreiheit`) und Englisch. Ein Hinweis erinnert 30 Tage vor der jährlichen Prüfung.
- Admin: Menü-Profile „Klassisch“ und „Strukturiert“, wählbar auch im Installer, sowie ein Menü-Editor für eigene Layouts mit Ziehen und Ablegen, Tastaturbedienung, Gruppen und Kachelseiten. Layouts gelten global oder je Site und lassen sich als JSON exportieren.
- Admin: „MultiSites“ verwaltet mehrere Sites als Admin-Kontext mit Akzentfarbe und eigenen Hostnamen. Über „Plugin-Zuweisung“ erscheinen Plugin-Menüs nur in den gewählten Sites; ohne Zuweisung gelten Plugins für alle.
- Admin: Das Menü „Cache & Wartung“ in der Kopfzeile leert Caches und schaltet den Wartungsmodus. Administratoren sehen Systemhinweise am Avatar, etwa zu fehlgeschlagenem Cron, fehlendem Backup oder verfügbaren Updates; die Systeminfo nennt PHP-Erweiterungen, OPcache und Datenbankversion.
- Beiträge: Neuer Beitragseditor mit Speicherstatus, Einstellungsspalte, SEO-Beschreibung mit Zeichenzähler und Fokusmodus (Strg+Umschalt+F); das Editor.js-Format bleibt gleich. Das Panel „Revisionen“ vergleicht Fassungen blockweise und stellt sie wieder her.
- Core: Die neue Konstante `CMS_PRIVATE_PATH` legt den privaten Speicher fest (geschützte Downloads, Formular-Anhänge, Exporte, Medien-Papierkorb). Ohne Angabe gilt `CMS/private/`; das Verzeichnis bleibt bei Core-Updates erhalten.
- Rechte: 14 neue Capabilities, darunter `manage_trash`, `manage_forms`, `manage_downloads`, `manage_feeds` und `manage_admin_menu`. Redakteure erhalten `manage_trash`, `view_editorial_calendar`, `manage_translations`, `upload_downloads` und `view_form_submissions`; `manage_knowledgebase` und `manage_newsletter` stehen in keiner Standardrolle.
- Entwickler: Neue Erweiterungspunkte `ContentTypes\ContentTypeRegistry`, `EditorJs\EditorJsBlockRegistry` (eigene Blöcke mit Server-Vorschau), `BatchJobService`, `DataRetentionService::registerRule()` und `AdminNoticeService::registerCheck()`. Neue Hooks wie `cms_form_submitted` und `cms_newsletter_subscribed`, neue Filter `cms_download_access` und `cms_member_export_data`.
- Plugins: Einheitliches Layout für Plugin-Adminseiten über die Funktionen `cms_plugin_workspace_open()`, `cms_plugin_workspace_close()` und `cms_plugin_dashboard()`. Die Kurzadresse `/admin/plugins/<plugin>` öffnet die Hauptseite eines Plugins; cms-importer 3.1.0 nutzt das neue Layout.

### Geändert
- Admin: Neues Layout mit heller Seitenleiste, Site-Umschalter und Benutzerbereich am Fuß; „Mein Profil“ und „Abmelden“ sind dorthin umgezogen, die Benachrichtigungs-Glocke entfällt. Plugin-Seiten stehen im Abschnitt „Aktive Plugins“, die Registrierung über `add_menu_page()` bleibt unverändert.
- **Achtung:** „Löschen“ verschiebt Beiträge, Seiten, Medien und Hub-Sites in den neuen Papierkorb, statt sofort zu löschen. Der tägliche Cron leert ihn nach 30 Tagen (0 = nie).
- **Achtung:** Beiträge lassen sich nur noch mit Beitragsbild, Kategorie und einer SEO-Beschreibung von 120 bis 160 Zeichen veröffentlichen oder planen; einen Schalter dafür gibt es nicht. Aktualisierungen veröffentlichter Beiträge, Entwürfe und private Beiträge sind ausgenommen.
- **Achtung:** Je Beitrag bleiben die letzten 30 Revisionen; ältere, auch aus früheren Versionen, entfernt die nächste neue Revision. Scheitert das Sichern einer Revision, wird der Beitrag trotzdem gespeichert.
- **Achtung:** Die Option „E-Mail-Verifizierung für neue Mitglieder erzwingen“ war bisher wirkungslos und wird jetzt durchgesetzt. Neue Konten bleiben bis zur Bestätigung (Link 48 Stunden gültig) `unverified` und können sich nicht anmelden.
- **Achtung:** Fehlversuche bis zur Login-Sperre (3 bis 20) und Sperrzeit (60 bis 3600 s) sind unter „Einstellungen → Sicherheit“ einstellbar. `MAX_LOGIN_ATTEMPTS` und `LOGIN_TIMEOUT` gelten nur noch ohne gespeicherte Einstellung und werden auf diese Bereiche begrenzt.
- Firewall: IPs mit Allow-Regel und angemeldete Konten mit `manage_settings` sind vom Rate-Limit und von automatischen Sperren ausgenommen. Bisher sperrte das Limit Administratoren bei zügigem Arbeiten für eine Stunde aus.
- Backups: Datei-Backups sichern `uploads/`, `themes/` und `plugins/`, aber nicht mehr `assets/`. Beim Wiederherstellen älterer Archive wird `assets/` übersprungen, sodass keine veralteten Bibliotheken zurückkommen.
- Datenbank: Schema v25 mit 32 neuen Tabellen und neuen Spalten in `posts`, `pages`, `site_tables`, `post_revisions` und `page_revisions`. `posts.status` ist jetzt `VARCHAR(20)` statt `ENUM`; neue Tabellen nutzen fest `utf8mb4_unicode_ci`.
- **Achtung:** Theme-Entwickler: Fehlerseiten müssen `error_code` auswerten, Themes mit nur `$errorCode` zeigen weiter 500. Eigene Themes müssen den Hook `main_nav` auslösen, sonst fehlen die Menüpunkte von Downloads, Knowledgebase und Newsletter.
- **Achtung:** Die Pfade `/downloads`, `/download`, `/newsletter`, `/kb`, `/glossar`, `/contact/<schlüssel>` und der Archiv-Slug der Feeds (Standard `/feeds`) gehören dem Core und können mit gleichnamigen Seiten kollidieren.
- **Achtung:** Plugin-Entwickler: `PluginDashboardRegistry::checkCapability()` verweigert unbekannte Capabilities, Bereiche mit erfundenen Rechtenamen sind für Nicht-Admins nicht mehr erreichbar. Routenparameter kommen als `$params` statt über `$_GET['action']` und `$_GET['id']`.

### Entfernt
- **Achtung:** Die Plugins `cms-feed`, `cms-downloads`, `cms-newsletter`, `cms-knowledgebase` und `cms-contact` lassen sich nicht mehr aktivieren. Aktive Exemplare werden deaktiviert, ihre Daten übernommen, alte Admin-Adressen leiten per 301 um.
- **Achtung:** Die globalen Sidebar-Helfer aus `admin/partials/sidebar.php` (etwa `isGroupActive()` und `sidebarTopLevelIcon()`) und `Database::invalidateFeedCache()` sind entfernt. Ersatz für Letzteres ist `FeedService::invalidatePublicFeedCache()`.
- Mediathek: Die nie erreichbaren Aktionen `save_filter_preset` und `delete_filter_preset` sind entfernt.

### Behoben
- Updates: Das Core-Update ersetzt in `plugins/` und `themes/` nur noch die mitgelieferten Ordner `cms-importer` und `cms-default`, alle anderen bleiben erhalten. Die Korrektur wirkt erst bei Updates ab 4.0.0.
- Updates: Während eines Updates liefen Anfragen in eine halb getauschte Installation (Fatal Errors „Class … not found“). Solange `CMS/cache/.update.lock` existiert, antworten Website, Admin, API und Cron mit 503; für Updates per FTP genügt eine leere Datei (höchstens 60 Minuten gültig).
- Core: Fehlerseiten ohne eigenes Template antworteten mit 500, auch die Wartungsseite statt 503; ein frisch entpacktes Vollpaket ohne `config.php` leitet zum Installer. Unter `/api` kommen Fehler als JSON, kritische Updates erscheinen unter „Updates“ als roter Hinweis.
- Core: `SITE_URL_PATH` wird nur noch als Präfix entfernt, Permalinks mit Jahr fangen `/download/…`, `/kb/…` und `/feed/…` nicht mehr ab. Unter PHP 8.5 entstehen keine Deprecation-Meldungen mehr, DNS-Fehler werden nicht mehr als SSRF-Sperre gemeldet.
- Server: `backups/.htaccess` und `logs/.htaccess` enthalten Regeln für Apache 2.2 und 2.4, statt je nach Version 500 zu erzeugen. `logs/` wird vom Update nicht ersetzt; bestehende Installationen übernehmen `logs/.htaccess` von Hand aus dem Paket.
- Mail und Benutzer: Klartext-Mails gingen als HTML hinaus, ohne SMTP kamen Umlaute in Betreff und Absender verstümmelt an. „Benutzer anlegen“ scheiterte im Strict-Mode von MySQL und MariaDB, Administratoren können sich nicht mehr selbst herabstufen oder sperren.
- Backups: Unvollständige und laufende Backups erscheinen mit Status in der Übersicht und lassen sich löschen, zwei Backups in derselben Sekunde überschreiben sich nicht mehr. Die Wiederherstellung erlaubt 250.000 Einträge, 4 GiB je Datei und 32 GiB entpackt.
- Sicherheits-Audit und Dashboard: „Letztes Backup“ erkennt die Backups des Backup-Dienstes, ausgeschaltete Firewall und Anti-Spam werden gemeldet. „Fehlgeschlagene Logins“ zählt nur noch Anmeldungen und MFA-Codes, HTTPS hinter Proxys wird erkannt.
- Editor: Die Blöcke „Download“, „Formular“ und „Button“ fehlten in der Blockauswahl, das „+“ zwischen zwei Blöcken verlor Eingaben. Der Seiteneditor verwarf eine geänderte Seitenvorlage, weil die Felder doppelt im Formular standen.
- SEO: `/en-pages.xml` und `/en-posts.xml` lieferten 404. Eine vom CMS erzeugte `robots.txt` wird bei geänderten Einstellungen neu geschrieben, „Sitemaps generieren“ und „robots.txt schreiben“ scheitern nicht mehr am Sicherheitstoken.
- Inhalte: Der Status „Privat (nur Mitglieder)“ ließ sich nicht speichern, Inhalte im Papierkorb geben jetzt ihren Slug frei. Versendete Newsletter-Kampagnen änderten sich mit ihrer Vorlage, der Abonnenten-Export endete still nach 5.000 Zeilen.
- Theme cms-default: Englische Seiten zeigten deutsche Theme-Texte, Standardmenüs verlinkten nicht vorhandene Seiten wie `/impressum`. Array-Parameter in der Adresse führten im Blog zu Fehler 500.
- Mitgliederbereich: Formulare in Plugin-Bereichen leiten nach dem Absenden mit 303 weiter, Fehlerseiten erscheinen mit Kopf und Fuß. Dashboard-Einstellungen aus dem Admin wirken, Landmarks, Überschriften und Meldungen sind barrierefrei ausgezeichnet.

### Sicherheit
- Host-Header: `Host`, `X-Forwarded-Host` und `X-Forwarded-Proto` landeten ungeprüft in Skript-URLs cachebarer Seiten (Cache-Poisoning). Erlaubt sind nur der Host aus `SITE_URL`, dessen `www`-Variante und Hub-Domains; Weiterleitungs-Header zählen nur hinter vertrauenswürdigen Proxys.
- Verschlüsselung: Gespeicherte Geheimnisse werden authentifiziert verschlüsselt (XChaCha20-Poly1305, ohne libsodium AES-256-GCM) statt mit AES-256-CBC ohne MAC, TOTP-Secrets liegen nicht mehr im Klartext. Neue Konstanten `CMS_ENCRYPTION_KEY` und `CMS_ENCRYPTION_KEYS_PREVIOUS` erlauben einen Schlüsselwechsel.
- MFA: Die Einrichtung verlangt das aktuelle Passwort, eine aktive MFA wird nie ersetzt. Passkeys ohne User Verification verlangen bei aktiver TOTP-MFA den Code; ungültige Codes sind je Konto begrenzt (10 in 15 Minuten, 30 in 24 Stunden).
- Anmeldung: Unbekannte Benutzernamen sind nicht mehr an der Antwortzeit erkennbar. Nach fünf Fehlversuchen in 15 Minuten verzögert ein Limit je Konto jeden weiteren Versuch um bis zu 30 s.
- Registrierung: Eine bereits registrierte Adresse erhält dieselbe Erfolgsmeldung wie eine neue, der Inhaber bekommt einen Hinweis per Mail. Ganz neutral ist die Antwort nur mit erzwungener E-Mail-Verifizierung.
- E-Mail-Adresse: Eine geänderte Adresse gilt erst nach Bestätigung über einen Link an sie. Bestätigungslinks lösen erst per Schaltfläche aus, nicht schon beim Abruf durch Mailfilter.
- Sitzungen: „Überall sonst abmelden“ im Mitgliederbereich und „Überall abmelden“ im Admin beenden alle Sitzungen und API-Tokens eines Kontos. Bisher ließen sich Tokens nur durch eine Passwortänderung entwerten.
- Datenschutz: Der DSGVO-Export enthält keine Zugangsgeheimnisse mehr (MFA-Secrets, Backup-Codes, Tokens, LDAP-DN). Selbstauskunft, DSGVO-Anträge, Bestellungen und Newsletter ordnen Daten nur über eine bestätigte Adresse oder das Konto zu.
- Mitgliederbereich: Nachrichten erreichen keine fremden Konten mehr über einen gleichlautenden Anzeigenamen. Löschantrag und Entfernen eines Passkeys verlangen das Passwort, Profilfelder werden per Allowlist geprüft.
- Installer: Die Sperre griff nicht, wenn die Zugangsdaten per `getenv()` kamen, der Installer war dann ohne Anmeldung erreichbar. „Datenbank bereinigen“ löschte mit dem Präfix `cms_` auch Tabellen wie `cms2_…`.
- Weiterleitungen: Offene Weiterleitungen über Backslash-Pfade im Admin und über `return_to` der Newsletter-Anmeldung sind geschlossen. Neuer Helfer `Security::safeLocalPath()`.
- Konfiguration und Backups: Der Cron-Token wird im Audit-Log maskiert, Kopien von `config/app.php` entstehen nur bei Änderungen mit Rechten `0640`. `CMS_BACKUP_PATH` verlegt Backups aus dem Webroot, sie lassen sich verschlüsseln und werden nur mit passenden Prüfsummen wiederhergestellt.
- Inhalte: Der WordPress-Importer übernimmt nur echte Rasterbilder, keine SVG, und prüft das CSRF-Token. Der Medienimport prüft Dateien wie der Upload, KI-Metadaten und das JSON-LD der Knowledgebase lassen kein Skript mehr durch; aus `cms-downloads` übernommene Dateien wandern in den privaten Speicher.
- Formulare: Die Eingangsbestätigung lässt sich nicht mehr zum Versand fremder Inhalte an beliebige Adressen nutzen (höchstens zwei je Adresse und Stunde). Das Rate-Limit zählt vor der Verarbeitung, die signierte Startzeit gilt 24 Stunden.
- Bibliotheken: DOMPurify 3.4.17, `symfony/mime` 8.1.10 (CVE-2026-45070), `symfony/yaml` und `symfony/serializer` 8.1.11 sowie SunEditor 3.4.3.

## [3.5.x] - 2026-11-08

Zusammenfassung der Versionen 3.5.0 bis 3.5.6 (2026-10-14 bis 2026-11-08). Das Feature-Release 3.5.0 fasst die Reihe 3.4 zusammen und bringt Client-IP-Erkennung hinter Proxy und CDN, cachebare Seiten für anonyme Besucher und viele eingesparte Datenbankabfragen; das Schema bleibt v23.

**Achtung:** API-Tokens, die vor 3.5.0 ausgestellt wurden, werden abgelehnt und müssen über `POST /api/v1/auth/token` neu angefordert werden.

### Hinzugefügt
- Proxy/CDN: Unter „Sicherheit → Firewall → Proxy / CDN & Client-IP“ erkennt das CMS anhand der eigenen Admin-Anfrage Proxy-Netze von Host-CDNs mit unbekannten Adressen (etwa Hostinger) und bietet sie zur Freigabe mit einem Klick an.
- SEO: Neuer Bereich „SEO → Suchmaschinen“ mit IndexNow, Google Search Console, Google Indexing API und Website-Verifizierung. Die Einstellungen lagen bisher unter Sitemap, Technisches SEO und Analytics; gespeicherte Werte bleiben erhalten.
- Website-Verifizierung: Bestätigungs-Meta-Tags für Google, Bing, Yandex, Seznam, Naver und Baidu. Eingetragen wird der Code oder der komplette Meta-Tag, gespeichert nur der `content`-Wert; fremde Meta-Tags werden abgelehnt.
- IndexNow: Schlüsselgenerator für hexadezimale Keys mit 16, 32 (empfohlen), 64 oder 128 Zeichen. Die Keydatei liegt auf Wunsch im Web-Root, sonst wird sie dynamisch ausgeliefert; manuell eingetragene Keys werden nach Protokoll geprüft.
- IndexNow: Optionale automatische Meldung (Standard: aus) für veröffentlichte, indexierbare Beiträge und Seiten, bei Übersetzungen auch für die englische URL. Der stündliche Cron meldet geplant veröffentlichte Beiträge nach und wiederholt vorübergehende Fehler (Netzwerk, 403, 429, 5xx).
- IndexNow: Die Warteschlange lässt sich sofort senden oder leeren. Eine Prüfansicht zeigt Key-Quelle, `keyLocation`, Beschreibbarkeit des Web-Roots, Antwortcodes und das Ergebnis des letzten Laufs.
- Kommentare: Autorname und Text lassen sich unter „Kommentare → Aktionen → Bearbeiten“ nachträglich ändern (Recht `comments.moderate`), Status und Datum bleiben. Jede Bearbeitung steht im Audit-Log, cms-default zeigt auf der Website „Bearbeitet vom Administrator“.
- Font Manager: TTF- und OTF-Schriften sind als „Legacy-Format“ markiert und lassen sich mit „Als WOFF2 neu laden“ umstellen. Zuordnungen bleiben erhalten.
- SEO: Das X-Profil aus „SEO → Social“ erscheint als `twitter:site` und mit der Facebook-Seite im Organisations-Schema (`sameAs`). Früher gespeicherter Header-Code ist unter „SEO → Technisch“ sichtbar und lässt sich entfernen.
- Datenschutz: Optionale Löschfrist für Aktivitäts- und Audit-Protokoll unter „Sicherheit → Sicherheits-Audit“ (Standard: aus, sonst 90 bis 3650 Tage). Die Akzentfarbe des Cookie-Banners ist einstellbar.

### Geändert
- Sessions: Anonyme GET- und HEAD-Anfragen starten keine Session mehr, Antworten ohne `Set-Cookie` bleiben für CDN und Reverse Proxy cachebar. Formulare, die eine Session brauchen, starten sie am Ende der Anfrage; abschaltbar mit `define('CMS_LAZY_SESSIONS', false)`.
- Datenbank: Neue Spalten `posts.has_locale_de` und `posts.has_locale_en` (generiert, mit Indizes) sowie `comments.edited_at` und `comments.edited_by`, die Schemaversion bleibt v23. 26 redundante Indizes werden einmalig gelöscht, sofern ein abdeckender Index existiert.
- IndexNow: Meldungen gehen als ein JSON-POST an `api.indexnow.org` (höchstens 10.000 URLs je Anfrage) statt einzeln an jede Suchmaschine. Bei 400, 403, 422 und 429 nennt die Oberfläche die Ursache, die manuelle Meldung zählt ignorierte Einträge.
- Font Manager: Google Fonts werden als WOFF2 statt TTF gespeichert (etwa 25 statt 140 KiB je Schriftschnitt), nur mit `latin` und `latin-ext`. Die Primärdatei lokaler Schriften wird vorgeladen, das Font-CSS ein Jahr gecacht.
- Abfragen: SEO-Analyse, Auth-Seiten, Schriften und Theme-Einstellungen lesen aus dem Options-Cache statt einzeln (bisher rund 20 Abfragen je Beitragsseite, etwa 15.000 beim SEO-Audit mit 1.000 Zeilen). Tag-Archive, Landing-Startseite, Tag-Wolke und Hub-Site-Tabellen kommen mit weniger Abfragen aus.
- Suche: Kandidaten werden nur mit den Suchspalten geladen, vollständige Zeilen erst für angezeigte Treffer. Einen FULLTEXT-Index gibt es bewusst nicht, weil er „update“ in „Sicherheitsupdate“ nicht findet.
- `.htaccess`: Fehlende statische Dateien unter `assets/`, `themes/`, `plugins/` und `uploads/` erhalten direkt eine schlanke 404, ohne das CMS zu starten. WOFF und WOFF2 werden nicht erneut komprimiert.
- RSS-Feed: Der Feed wird 5 Minuten je Sprache zwischengespeichert. HEAD-Anfragen, Prefetch, Crawler und Monitoring zählen nicht mehr als Aufruf.
- Admin: Rund 390 Formular-Labels sind mit ihren Feldern verknüpft, Icon-Buttons haben `type="button"` und deutsche `aria-label`. Die CPU-Messung kommt ohne `sleep(1)` aus.

### Entfernt
- Sitemap: Die Schalter für den Ping an Google und Bing, beide Dienste sind abgeschaltet. Die Sitemap-Seite zeigt stattdessen, wo die Index-Datei in den Webmaster-Tools eingereicht wird.
- Theme cms-default: Die wirkungslosen Customizer-Optionen „Mobiles Menü“, „Artikel pro Seite“ (es gilt „Einstellungen → Allgemein“), „Anzahl Beiträge auf Startseite“ und „Hero-Artikel Quelle“.

### Behoben
- Seiten: In 3.5.0 endete das Speichern mit HTTP 500, wenn die Vorlage keine Zusatzfelder hat (etwa „Standard“). Die Korrektur erschien als 3.5.1 nur im Repository und kommt erst mit 3.5.2 über den Core-Updater.
- Admin: Unerwartete Fehler beim Speichern von Seiten und Beiträgen und in Formularaktionen der Verwaltungsseiten führen nicht mehr zur 500-Fehlerseite. Sie werden protokolliert und als Hinweis angezeigt, Eingaben bleiben erhalten.
- Beiträge: Jeder Seitenaufruf setzte `updated_at` neu, Beitragsliste, Sitemap-`lastmod` und `dateModified` zeigten das Datum des letzten Besuchs. Das Datum ändert sich nur noch bei echten Änderungen, eine einmalige Reparatur setzt betroffene Werte auf die letzte Autorenänderung zurück.
- Editor: `noindex` und `nofollow` ließen sich bei Beiträgen und Seiten nicht speichern, weil nicht angehakte Checkboxen nicht übertragen werden. Das SEO-Panel sendet beide Werte jetzt ausdrücklich.
- IndexNow: „Kürzlich veröffentlichte Inhalte melden“ übermittelte `noindex`-Inhalte, aber keine englischen URLs; die Auswahl entspricht jetzt der Sitemap. Die Search-Console-Property wird beim Speichern geprüft.
- Installation: Neuinstallationen legten die Tabelle `pages` ohne `title_en` und `content_en` an, der erste Sitemap-Aufbau schlug fehl.
- Plugin cms-importer: Der Import-Dienst wurde nie geladen. Die 34 fehlenden Methoden für Beitrags- und Seitenimport und die Vorschau sind wiederhergestellt.
- Verwaltung: Fatal Errors durch statische Logger-Aufrufe in Admin-Modulen sind behoben. Mail-Aktionen verlieren keine Werte mehr, Marketplace-Einstellungen werden gespeichert, ungültiges Karten-JSON überschreibt keine Hub-Site-Karten.
- Beiträge und Seiten: Die Verwaltung schrieb bei jedem Aufruf die Standardkategorien neu und leerte dabei den Feed-Cache.
- Theme cms-default: Tag-Links mit eigenen oder englischen Slugs führten ins 404. Newsletter-Formulare zeigten auf eine nicht vorhandene Route und leiten jetzt zur Registrierung weiter.
- Theme cms-default: Die Optionen „Inhalts-Layout“, „Zurück-nach-oben-Button“ und „Autor anzeigen“ wirken jetzt. Upgrade-Links in Abo-Hinweisen führen nach `/member/subscription`.
- HTTP-Client: Ein in `headers` übergebener `User-Agent` wurde zusätzlich zum Standardwert gesendet und ersetzt ihn jetzt.

### Sicherheit
- Client-IP: Neuer `TrustedProxyService`. Ohne Konfiguration gelten nur die offiziellen Cloudflare-Bereiche als vertrauenswürdig, private Netze erst mit `private` oder `auto`, sodass ein lokaler Proxy keine gefälschten IPs aus `X-Forwarded-For` übernimmt.
- Client-IP: `CF-Connecting-IP` und Länder-Header wie `CF-IPCountry` werden nur von vertrauenswürdigen Proxies gelesen. Schlüsselwörter: `auto`, `private`, `cloudflare`, `*`, `off`; die Konstante `CMS_TRUSTED_PROXIES` hat Vorrang vor der Admin-Einstellung.
- API: Tokens enthalten den Claim `pwf` (Fingerabdruck des Passwort-Hashes), eine Passwortänderung oder ein Reset entwertet alle Tokens des Kontos. Tokens ohne `pwf` werden mit `invalid_token` abgelehnt.
- HTTP-Client: Der SSRF-Filter erkannte IPv4-gemappte IPv6-Adressen (`::ffff:127.0.0.1`), NAT64 und CGNAT nicht. Header mit Steuerzeichen oder ungültigem Namen werden abgelehnt.
- Mitgliederbereich: Beim Umbenennen von Ordnern waren `../` und `\` erlaubt (Pfad-Traversal im eigenen Upload-Bereich).
- Medien: `/media-file` liefert `uploads/import/` nur an Admins. Private Mitgliederpfade ließen sich auf Dateisystemen ohne Groß- und Kleinschreibung mit `Member/…` erreichen.
- Konto: Nach einer Änderung der E-Mail-Adresse erhält die bisherige Adresse einen Hinweis mit maskierter neuer Adresse, Zeitpunkt und IP.
- Font Manager: Lokales Font-CSS wird nur aus erlaubten Eigenschaften neu aufgebaut, Font-Pfade aus der Datenbank gelten nur unterhalb von `uploads/fonts/`.

## [3.4.x] - 2026-10-14

Zusammenfassung der Versionen 3.4.00 bis 3.4.25 (2026-09-05 bis 2026-10-14). Mit 3.4.00 kommen KI-Funktionen in den Admin-Bereich (Übersetzung, SEO- und Inhaltsentwürfe), gesteuert über Richtlinien und Kontingente, und der Updater prüft Pakete verpflichtend. Ab 3.4.02 laufen Admin, Mitgliederbereich und Frontend unter der Produktiv-CSP.

**Achtung:** Ab 3.4.18 ist PHP 8.4.1 oder neuer nötig (Symfony 8.1). Eine bestehende `config.php` mit `8.4.0` bricht das Update nicht ab.

**Achtung:** Seit 3.4.16 enthält die `.htaccess` `ErrorDocument`-Regeln mit dem Pfad `/index.php`. Bei Installation in einem Unterverzeichnis muss der Pfad angepasst werden.

**Achtung:** Vorhandene Backups `config/app.php.backup.*` nach dem Update von Hand löschen. Ohne `.htaccess`-Schutz (etwa unter nginx) waren sie als Klartext mit Datenbank-Passwort und Schlüsseln abrufbar. Neue Backups heißen `config/app.backup-<Datum>.php` und geben beim Aufruf nichts aus.

### Hinzugefügt
- KI: Atomare Tages- und Monatskontingente (UTC), höchstens zwei Wiederholungen und Rückfall auf andere Provider nur nach Richtlinien- und Kontingentprüfung. Das Betriebsprofil „Alle Funktionen“ umgeht keine Rollenrechte, Sprachfreigaben oder Kontingente.
- KI-Übersetzung: „Mit AI nach EN übersetzen“ arbeitet Block für Block mit Fortschrittsanzeige, Abbrechen und Fortsetzen, auch bei mehr als 120 Blöcken. Englische Hub-Site-Felder haben zusätzlich „Aus DE kopieren“.
- Seitenvorlagen: Der Seiteneditor bearbeitet in `theme.json` deklarierte Vorlagen samt validierter Zusatzfelder. Sie werden in Seiten und Revisionen gespeichert und stehen beim Rendern als `$page['meta']` bereit.
- API: Bearer-Anmeldung für `/api/*` über `JWT_SECRET` (mindestens 32 Zeichen). `POST /api/v1/auth/token` stellt Tokens nur für eine angemeldete Session aus (10 je Stunde), `POST /api/v1/auth/refresh` erneuert sie (30 je Stunde).
- Wartungsmodus: Die Option `maintenance_mode` wirkt jetzt (HTTP 503 mit `Retry-After` und `noindex`). Admins, Login-, Passwort- und MFA-Routen sowie `/health` bleiben erreichbar; `GET /health` antwortet bei aktivierter Option `monitor_health_endpoint_enabled`.
- Fehlerseiten: `Router::renderError()` rendert jeden HTTP-Fehlercode mit der Fehlerseite des aktiven Themes. Die `.htaccess` leitet 400, 401, 403, 404, 405, 408, 410, 413, 414 und 429 per `ErrorDocument` dorthin.
- CSV: Export und Import für Weiterleitungen (bis 2 MB bzw. 5.000 Zeilen) und für SEO-Metadaten aller Beiträge unter `/admin/seo-meta`. Der 404-Monitor exportiert im Importformat der Weiterleitungen.
- Suche: Sortierung per `?sort=relevance` oder `?sort=date`, Plugins liefern Treffer über den Filter `search_results`. cms-default bietet im Suchformular Inhaltstyp und Sortierung an.
- Entwickler: Filter `cms_sitemap_entries` für Plugin-URLs in `plugins.xml`, Filter `cms_public_form_persistent_token` für öffentliche Formulare und `SEOService::getCurrentSeoPayload()` für Themes mit eigener Head-Ausgabe. `wp_enqueue_style/script` und verwandte Funktionen laden Dateien jetzt tatsächlich.
- Plugins: Einheitliches Design für alle Plugin-Adminseiten im Stil der Kernseiten. Die Helfer `cms_plugin_public_*` für lokalisierte Routen stellt der Core bereit.
- Datenschutz: Ein täglicher Cron löscht `page_views` nach 365 Tagen, `core_web_vitals` und `not_found_logs` nach 90 Tagen und Tageslogs nach 30 Tagen. Anpassbar über den Filter `cms_data_retention_days`.

### Geändert
- Systemvoraussetzung: Neue Konstante `CMS\Version::MIN_PHP = '8.4.1'`. Plattformprüfung, Updater, Statusseite und Sicherheits-Audit nutzen sie.
- Datenbank: Schema v22 (3.4.00) mit der Tabelle `ai_quota_usage`, Schema v23 (3.4.13) mit Index `posts.idx_status_published` und den Spalten `title_en`, `content_en`, `excerpt_en` in `cms_posts`. Die Migration ist idempotent.
- Updates: Beim Austausch des Core bleiben `config/`, Uploads, Cache, Logs und Backups erhalten. Installer und Updater zeigen installierte und angestrebte Core- und Schemaversion.
- Performance: Der neue `OptionStore` lädt alle `autoload`-Optionen mit einer Abfrage (Startseite 58 statt 122 Abfragen). Seit Schemaprüfungen einmal je Codestand laufen, sinkt die Zahl weiter: Startseite 61 → 15, Blog 63 → 17, 404-Seite 89 → 17.
- Suche: `/search` findet nur Inhalte, die alle Begriffe im sichtbaren Text enthalten; bisher trafen Wörter wie „Version“ praktisch jeden Beitrag. Groß- und Kleinschreibung und Akzente spielen keine Rolle, Begriffe bis 3 Zeichen müssen am Wortanfang stehen.
- Bibliotheken: Symfony-Komponenten 8.1.8, `symfony/ai-platform` 0.14.1, Carbon 3.14.2, LdapRecord 4.0.8, TNTSearch 5.3.0, Dompdf 3.1.6, Editor.js 2.31.7, SunEditor 3.3.3, Tabler 1.6.1 und Tabler Icons 3.48.0.
- Admin-Seitenleiste: Plugin-Menüs stehen in einem eigenen, alphabetisch sortierten Abschnitt „Plugin-Erweiterungen“ nach „System“. Hauptmenütitel folgen dem Schema `<Familie> | <Name>`.
- Schema.org: Die Auswahl ist auf ausgegebene Typen begrenzt (Beiträge `Article`, `BlogPosting`, `NewsArticle`; Seiten `WebPage`, `Article`, `Organization`). Gespeicherte Altwerte fallen auf den Standard zurück.
- Editor.js: Die Oberfläche ist komplett deutsch. Der Renderer gibt Blöcke mit CSS-Klassen statt Inline-Styles aus.
- Rollen und Rechte: Rechte werden über Schalter „Erlaubt“ und „Nicht erlaubt“ gesetzt. „Standardrechte wiederherstellen“ füllt leer gespeicherte Rollenrechte.

### Entfernt
- Admin: Zwölf tote Admin-Einstiege, die mit Fatal Error abbrachen, etwa `backup`, `rbac` und `seo`. Die alten URLs leiten auf die aktuellen Seiten um.
- Assets: Ungenutzte Bundles und Dateien (etwa 128 MB), darunter SimplePie, Grid.js und alte Editor.js-Lader.
- Sitemaps: Der Ping an Google und Bing. Kategorien und Tags verlieren die wirkungslosen Felder „Farbe“ und „Sofort veröffentlichen“.

### Behoben
- CSP: Admin, Mitgliederbereich und Frontend funktionierten unter der Produktiv-CSP nicht, weil Trusted Types ohne Policy jede `innerHTML`-Zuweisung blockierten. Eine Runtime mit DOMPurify 3.4.16 liefert die `default`-Policy, rund 800 `style`-Attribute werden in einen `<style nonce>`-Block umgewandelt.
- Bibliotheken: Der SMTP-Versand brach ab, weil `egulias/email-validator` fehlte. Carbon, Übersetzungskataloge, AI Platform und die TOTP-QR-Codes (jetzt lokal als SVG) funktionieren wieder, SunEditor startet wieder statt der nackten Textarea.
- SEO: Das Standard-Theme gab nur `description` aus und überall den Website-Namen als Titel. Jetzt kommt die komplette Core-SEO-Ausgabe, Fehler-, Such-, Login- und Mitgliederseiten erhalten `noindex`.
- SEO: Aus WordPress importierte Titelvorlagen erschienen als Rohplatzhalter wie `%sitename% %sep% %title%`, Yoast- und Rank-Math-Variablen werden jetzt aufgelöst. Beiträge verloren ihr `Article`-Markup, weil der Renderer angebotene Typen wie `FAQPage` oder `HowTo` zu `WebPage` machte.
- Sitemaps: Ohne vorherigen Cron-Lauf lieferten die Teil-Sitemaps 404. Sie entstehen jetzt bei Bedarf und enthalten nur indexierbare, selbstkanonische URLs.
- Externe Links: Redaktionelle Inhalte setzten auf jeden externen Link `rel="nofollow"`. Nur Nutzerinhalte wie Kommentare erhalten noch `nofollow ugc`.
- Analytics: Die unter „SEO → Analytics“ gepflegten IDs (GA4, GTM, Matomo, Meta Pixel) wurden nirgends ausgegeben. Sie laden jetzt nach Einwilligung in „Analytics“ bzw. „Marketing“.
- Domains: Die Seite lief mit und ohne `www` mit HTTP 200, Chrome zeigte unter `www.` keine Bilder. Der Alias leitet per 301 auf den Host aus `SITE_URL`, AVIF wird mit korrektem MIME-Typ ausgeliefert.
- Installation: Neuinstallationen brachen bei `CREATE TABLE pages` mit Fehler 1060 ab, `/blog` lieferte bis zum ersten Aufruf von `/admin/posts` HTTP 500.
- Einstellungen: Speichern unter `/admin/settings` erzeugte `config/app.php` neu, manuell gesetzte `LDAP_*`-, `JWT_*`- und `SMTP_*`-Konstanten gingen verloren. Passwörter mit `'` oder `\` wurden beschädigt.
- Router: POST auf eine reine GET-Seite liefert 405 statt 404. Fehlgeschlagene CSRF-Prüfungen, Wartungsmodus und schwere Fehler zeigen die Fehlerseite des aktiven Themes.
- Mitglieder-Beiträge: Erneutes Speichern eines eingereichten Entwurfs löschte Vorlage, Autorangaben, Zusatzkategorien, geplante Termine und SEO-Metadaten.
- Theme cms-default: Abmelden war unmöglich, weil Logout-Links ohne CSRF-Token liefen. Das mobile Menü ließ sich bis 720 px nicht öffnen, `/tag` endete mit HTTP 500, die Startseite blieb leer und die Suchseite zeigte keine Titel.
- Barrierefreiheit cms-default: Sprunglink, Fokusrahmen, Tastaturbedienung der Untermenüs und Kontraste nach WCAG AA. Auf den Testseiten meldet axe-core 0 statt 38 Regelverstöße.
- Archive und Suche: Sehr große Seitenzahlen führten zu HTTP 500, leere und überzählige Archivseiten liefern jetzt 404. Die Suche zeigte ohne Suchbegriff alle Seiten und fand Entwürfe und geplante Beiträge.
- Kontaktformular und Einstellungen: Das Kontaktformular von cms-default lieferte beim Absenden immer 404. „Kommentare aktivieren“ und das Feld `robots.txt` unter „Einstellungen → Allgemein“ werden ausgewertet.
- Rechte und Limits: Die Berechtigungsmatrix ließ sich wegen doppelter Einträge nicht speichern. Abo-Limits verweigerten immer Speicherplatz, der erste Mitglieder-Upload je Seitenaufruf scheiterte mit 403.
- OPcache-Warmup: Nach Deploys brachen Seiten mit „Cannot redeclare class“ oder `Class "DashboardModule" not found` ab. Der Warmup läuft nach der Antwort und überspringt eingebundene Dateien.
- Editor.js: Formulare mit Editor.js-Feldern wurden teils nicht abgeschickt. Zitatquellen, vertikale Ausrichtung im Media-Text und Spoiler werden wieder dargestellt.
- KI-Einstellungen: Ein leeres Feld „Erlaubte Sprachen“ blendete alle KI-Schaltflächen im deutschen Editor aus, es gilt jetzt `de,en`. Fehlgeschlagene Übersetzungsblöcke werden einmal automatisch wiederholt.

### Sicherheit
- Updater: Installationsweite Sperre gegen parallele Läufe, verpflichtende SHA-256-Prüfung, DNS-Pinning gegen Rebinding und eine erhaltene Wiederherstellungskopie bei teilweisem Rollback.
- KI: Eine Laufzeit-Richtlinie erzwingt Funktions-, Provider- und Sprachfreigaben. Cloud-Provider brauchen HTTPS, Ollama ist auf interne Hosts beschränkt, blockweise Übersetzungen laufen in einer serverseitigen Sitzung mit festen Grenzen.
- Rate-Limits: Bei Datenbanken in UTC zählten Login-, Reset-, Registrierungs-, API- und Kontakt-Limits nie, weil Server- und PHP-Zeit abwichen. Die MySQL-Sitzungszeitzone folgt jetzt dem PHP-Offset.
- Rate-Limits: Neue Grenzen für Registrierung (5 in 15 Minuten), Kontaktformular und Checkout (je 5 pro Stunde), Suche (30 pro Minute) und Nachrichten (30 in 10 Minuten).
- Reverse Proxy: Optionale Konstante `CMS_TRUSTED_PROXIES` (IPs oder CIDR). Hinter einem Proxy sperrten fünf Fehlversuche den Login für alle.
- Zwei-Faktor: Nach 5 falschen Codes ist erneut das Passwort nötig, bereits verwendete TOTP-Codes werden abgelehnt. MFA abschalten, Passkey registrieren und E-Mail ändern verlangen das aktuelle Passwort.
- Konten: Passwortwechsel und -Reset beenden alle anderen Sitzungen, sichtbar unter „Aktive Sessions“. `user_meta` erhält einen eindeutigen Schlüssel, vorher entstand bei jedem Speichern eine weitere Zeile.
- Uploads: Doppelendungen wie `datei.php.jpg` und weitere ausführbare Endungen sind gesperrt. `uploads/member/`, `uploads/import/` und die Importer-Verzeichnisse sind nicht mehr per URL abrufbar; unter nginx sind die Sperrregeln selbst zu setzen.
- `.htaccess`: Backup- und Editor-Dateien, `.git`, `.svn` und `vendor/` werden nicht mehr ausgeliefert, unter `assets/` keine PHP-Dateien und Paket-Metadaten.
- CSP: Inline-Skripte tragen den Request-Nonce, Inline-Event-Handler sind durch `data-cms-*`-Attribute ersetzt. Analytics-IDs werden streng geprüft, die CSP öffnet sich nur für konfigurierte Anbieter.
- Zugriff: Rollen ohne globales Beitragsrecht konnten fremde Beiträge über manipulierte URLs oder Formulardaten ändern oder löschen. `/api/v1/pages/<slug>` liefert Entwürfe und private Seiten nur mit `manage_pages`.
- Mitglieder-Plugins: POST-Anfragen an Plugin-Bereiche müssen von der eigenen Site kommen. Mit `'csrf' => 'core'` erzwingt der Core zusätzlich ein Token.
- Weitere Korrekturen: Schutz vor Formel-Injection im CSV-Export, maskierte LIKE-Platzhalter in der Suche, kein `javascript:` im Weiterleitungsimport, ReDoS im Hyperlink-Tool. Im Installer ist der Debug-Modus standardmäßig aus.

## [3.3.x] - 2026-09-05

Zusammenfassung der Versionen 3.3.0 bis 3.3.81 (2026-05-24 bis 2026-09-05).

### Hinzugefügt
- AI: Der Content Creator ist ein geschützter Admin-Arbeitsablauf. Aus einem redaktionellen Briefing und optionalem Kontext entstehen Kurzfassungen, Gliederungen oder CTA-Varianten als Entwürfe, die weder automatisch gespeichert noch veröffentlicht werden.
- AI: Die Editor-Aktion „SEO mit AI füllen“ erzeugt aus den freigegebenen Haupttext-Blöcken einen ungespeicherten Entwurf für Kurzfassung, Fokus-Keyphrase, Keywords, Meta-, Open-Graph- und X-Texte, Twitter Card, Schema-Typ, Sitemap und Robots. Titel, Slug, Canonical-, Bild- und hreflang-Felder bleiben unangetastet.
- Updates: Ein versionsgeführter Datenbank-Updater bringt bestehende Installationen auf den aktuellen Schema-Stand. Er verweigert automatische Downgrades, führt nur idempotente Migrationen ohne Datenlöschung aus und schreibt Core- und Schema-Version erst nach Erfolg fort.
- Updates: `CMS/update.php` startet den Updater im Browser (nur mit Recht `manage_settings`, CSRF-geschützt) oder auf der Kommandozeile mit `php update.php --status`, `--dry-run` oder ohne Parameter. Der Installer nutzt denselben Updater, Neuinstallationen speichern Core- und Schema-Stand sofort.
- Seiten und Beiträge: Das optionale Feld „Aktualisierungsdatum“ wird unabhängig vom automatischen Änderungsdatum gepflegt. Nur wenn es gesetzt ist, zeigen Detailseiten einen Hinweis und die Startseite ein „Update“-Badge.
- Beiträge: Die Checkbox „Als neuen Beitrag behandeln“ setzt das Veröffentlichungsdatum auf das Aktualisierungsdatum. Der Beitrag rückt auf Startseite, Archiv, Sitemap und im RSS-Feed wieder nach oben, Slug-Weiterleitungen bei datumsbasierten Adressen zeigen auf das neue Datum.
- Beiträge: Das Feld „Website des alternativen Autors“ (nur HTTP- oder HTTPS-Adressen) lässt den Autorennamen auf diese Website verlinken, in neuem Tab statt zur internen Autorenseite. Theme cms-phinit nutzt die Adresse in Autorbox, Beitragskopf, Artikelkarten und Startseiten-Grid.
- Theme cms-phinit: Das `[UPDATE]`-Badge erscheint auch im Headerbild der Beitragsdetails, in allen drei Beitragsvorlagen. Lesezeit (oben links) und Update-Badge (unten rechts) sind eckig und schließen bündig mit dem Bildrand ab.
- Kategorien und Tags: Ein optionaler „Slug (EN)“ ergänzt den Haupt-Slug. Archive reagieren je Sprache auf den passenden Slug (`/kategorie/…`, `/category/…`, `/tag/…`), Listen verlinken lokalisiert, und Slug-Änderungen erzeugen Weiterleitungen in der jeweiligen Sprache.
- SEO: Unter „IndexNow & Google Submission“ lassen sich alle Seiten und Beiträge eines Zeitraums (24 Stunden bis 6 Monate) in einem Schritt an IndexNow melden, höchstens 500 Adressen je Typ.
- SEO: Kürzlich veröffentlichte Inhalte können per Checkbox auch an Google gemeldet werden. Ein Google-Access-Token lässt sich unter „Sitemap & Indexing“ verschlüsselt (AES-256-CBC) speichern, die manuelle Eingabe ist dann optional.
- Rechtstexte: Der Schalter „Magazin / Blog / News“ in den Website-Funktionen ergänzt das Impressum um einen Verantwortlichen nach § 18 Abs. 2 MStV. Ohne eigene Anschrift wird die Firmenanschrift verwendet.
- Kommentare: Der Button „Papierkorb leeren“ löscht nach Bestätigung alle Kommentare im Papierkorb endgültig. Er erscheint nur mit Löschrecht und bei vorhandenen Einträgen.
- Tabellen und Hub-Sites: Spalten und Zeilen im Tabellen-Editor sowie Kacheln im Hub-Site-Editor lassen sich per Drag & Drop umsortieren, Kacheln auch per Tastatur über Auf- und Ab-Buttons.
- Hub-Sites: Breite (`hub_feature_image_width`, 20 bis 60 %) und Höhe (`hub_feature_image_height`, 160 bis 520 px) der Featured-Bilder sowie der Abstand zwischen Kartenreihen (`hub_card_row_gap`, mindestens 30 px) sind einstellbar. Themes erhalten die Werte als CSS-Variablen.
- Hub-Sites: Eine Autorenbox lässt sich je Hub-Site einschalten (`hub_show_author_box`). Kachelbilder können hochgeladen oder aus der Mediathek gewählt werden, mit Vorschau.
- Seiten: Das Feld „SEO-Tags / Keywords“ wird als `<meta name="keywords">` ausgegeben. Die Option „Eingeklapptes Inhaltsverzeichnis unter dem Titel anzeigen“ blendet ab zwei Überschriften ein aufklappbares Verzeichnis ein, unabhängig vom Theme.
- Editor: Der Block „Bild + Text“ stellt ein Bild links oder rechts neben formatierten Text. Bildbreite, Alt-Text, Skalierung, vertikale Textausrichtung, optionale Überschrift, dezenter Rahmen und Abstände oben und unten sind einstellbar.
- Editor: Bild und formatierter Text lassen sich gemeinsam in einen Text+Bild-Block einfügen. Das Bild wird hochgeladen (auch eingebettete Base64-Bilder), Links, Fett, Kursiv, Listen und Zitate bleiben im Textbereich erhalten.
- Editor: Der Zitat-Block bietet vier Designs: Balken (Standard), Karte, Minimal und Anführungszeichen. Der Balken ist dünner und passt sich über Theme-Variablen dem Dark Mode an.
- Editor: Blöcke lassen sich über „Block kopieren“ oder Strg/Cmd+C in einen anderen Editor-Bereich übertragen. Typ, Daten und Einstellungen wie Anker, Einzug, Ausrichtung und Zuschnitt bleiben erhalten.
- Editor: Der Einzelbild-Block hat das Feld „Quellwebsite (URL)“. Im Frontend erscheint nach der Bildunterschrift ein externer Link „QUELLE ↗“ (neuer Tab, `nofollow`).
- Editor: Der Trennstrich ist ein eigenes Werkzeug mit den Stilen Linie, Strich und Stern, Breite 8 bis 100 % und Dicke 1 bis 6 px.
- Editor: Bildblöcke haben die Optionen „Skalierung“ und „Max. Höhe“ und übernehmen Bilder auch aus der Mediathek. Abstandsblöcke bieten zusätzlich 10, 150 und 200 px.
- Editor: Hinweise (`alert`) sind ein eigener Block, Editorbereich und Werkzeugleisten haben ARIA-Statusangaben. Die Formatierungsleiste bietet Textfarbe, Spoiler, Durchstreichen und Markieren; bei Links lassen sich `target` und `rel` setzen.

### Geändert
- Datenbank: Schema- und Migrationsverwaltung nutzen die gemeinsame Schema-Version v21. Neue Spalten: `content_updated_at` (Seiten, Beiträge), `author_display_url` (Beiträge), `show_title_toc` (Seiten) und `slug_en` (`post_categories`, `post_tags`).
- AI-Übersetzung: Große Artikel gehen in Teilen an den Provider (höchstens 3.500 Zeichen und 20 Segmente je Teil). Route und Browser warten bis zu fünf Minuten statt bisher 45 Sekunden.
- WordPress-Import: Gutenberg-HTML wird in Editor.js-Blöcke umgewandelt. Media-Text-Blöcke werden zu Text+Bild-Blöcken, Galerien zu Galerie-Blöcken mit allen Bildern und Bildunterschriften.
- Editor: Große Seiten und Beiträge öffnen im Admin flüssiger. Vorschaubilder laden verzögert, und bei sehr vielen Blöcken entfallen die Einfügebuttons zwischen den Blöcken.
- Editor: Alle aktiven Blöcke stehen in allen Editoren und in den Blocklisten für AI und Übersetzung bereit. Blockeigenschaften erscheinen als schmale Leiste links, Blockrahmen nur noch beim Überfahren mit der Maus.
- Editor: Titel in Text+Bild-Blöcken werden als `h4` ausgegeben. Das globale Inhaltsverzeichnis ist standardmäßig nicht mehr nummeriert.
- Mitgliederbereich: Das Profilfeld „Über mich“ nutzt den Block-Editor. Die Autorenseite im Theme cms-default rendert die Biografie als HTML, bisherige Freitexte behalten ihre Zeilenumbrüche.
- Hub-Sites: Der Renderer gibt zusätzlich BEM-Klassen wie `hubsite`, `hubsite-card` und `hubsite-card--layout-{standard|feature|compact}` aus. Kartenbilder haben `width`- und `height`-Attribute, was Layoutverschiebungen (CLS) verringert.
- Übersetzungen: Der Fallback-Katalog greift auch, wenn Symfony einen unbekannten Schlüssel unverändert zurückgibt. Neue deutsche und englische Texte decken die Detailseiten für Speaker, Experten, Unternehmen und Events ab.
- Theme cms-phinit: Das Update-Badge ist dunkler goldfarben (`#8a5a05`) und hat im Dark Mode einen warmen hellen Hintergrund. Das Kategorie-Badge der Startseiten-Karten sitzt eckig und bündig oben links.

### Entfernt
- Rechtstexte: Die Impressum-Vorlage (jetzt Version 2026.07.27) enthält keinen Hinweis auf die abgeschaltete EU-Streitschlichtung (OS-Plattform) und keinen Passus zur Verbraucherschlichtung mehr. Das zugehörige Feld ist entfallen.
- Kategorien: Zusatzdomains für Beitragskategorien sind entfallen, der Router leitet keine Domains mehr auf Kategoriearchive weiter. Domains von Hub-Sites bleiben unverändert.
- Editor: Nicht genutzte Werkzeug-Bundles (Checkliste, Karussell, Spalten, alter ESM-Kern, Zuschnitt- und Zeichendateien) und das alte externe Galerie-Bundle sind entfernt. Bestehende Inhalte werden weiter dargestellt.

### Behoben
- Editor: Zweite Editoren im Formular, schnell übernommene Inhalte oder überlappende automatische Speicherungen konnten einen veralteten Stand speichern. Das Formular wartet jetzt auf alle Editor-Instanzen, Speicherungen laufen nacheinander, und ein Speicherfehler bricht das Absenden ab.
- Editor: Ein einzelner defekter Block bricht nicht mehr Darstellung oder Speichern des ganzen Artikels ab. Galerie-Blöcke zeigten im Admin einen Fehler-Platzhalter, Galeriebilder tauchten nach dem Speichern mehrfach auf.
- Editor: Breite, Ausrichtung und Skalierung des Bilder-Blocks hatten im Frontend kaum Wirkung. „Normal“ zeigt jetzt die natürliche Bildbreite, „Breit“ bis 1000 px, „Strecken“ 100 %.
- Editor: Text+Bild-Blöcke verloren im Frontend ihre Abstände oder ihr Spaltenlayout und zerfielen beim erneuten Einlesen in Einzelblöcke. Abstandsblöcke zeigten nicht immer die gewählte Höhe.
- Editor: Inline-Formate im Zitat-Text gingen beim Speichern verloren, formatierter Text ließ sich nicht einfügen. Zitat-Text und Quelle verhalten sich jetzt wie der Absatz-Block.
- Editor: Automatisch erzeugte Dateinamen als Bildunterschrift (z. B. `grafik.png`) erscheinen nicht mehr im Frontend und nicht mehr im `alt`-Attribut.
- Editor: Überschriften in Text+Bild-Blöcken führten ohne PHP-Erweiterung `mbstring` zu einem fatalen Fehler. Checklisten blieben nach dem Neuladen nicht erhalten, und die Einstellungsmenüs der Blöcke verschwanden hinter nachfolgenden Blöcken.
- Kategorien und Tags: Die Buttons zum Anlegen öffneten das Seitenpanel nicht, das Panel war transparent, und bei Erfolg erschien „Speichern fehlgeschlagen.“.
- Kommentare: Die Sammelaktion „Endgültig löschen“ reagierte nicht, wenn der Bestätigungsdialog einen Fehler warf. Dann übernimmt der native Dialog des Browsers.
- Hub-Sites: Änderungen im Template-Customizer erschienen nicht auf bestehenden Hub-Sites, das gewählte Karten-Layout kam im Frontend nicht an. Das Inhaltsverzeichnis war im Dark Mode schlecht lesbar.
- Admin-Menü: Plugins mit gleicher Menüposition überschrieben sich, lange Plugin-Menüs überdeckten Logo und Fußbereich. Plugin-Adminseiten werden ins Core-Layout eingebettet, verschachtelte Routen unter `/admin/plugins/...` öffnen zuverlässig.
- Sitemap: `pages.xml` ist alphabetisch sortiert, `posts.xml`, `images.xml` und `news.xml` nach Veröffentlichungsdatum absteigend.
- Admin: Tabler Icons kamen noch von einem CDN und werden jetzt vom eigenen Server geladen.

### Sicherheit
- AI: Content Creator und „SEO mit AI füllen“ prüfen Berechtigungen, Feature- und Provider-Freigaben, CSRF und Größenlimits. Der Content Creator nutzt Schutzregeln gegen Prompt-Injection, die SEO-Aktion schreibt nur eine feste Liste erlaubter Felder.
- Theme cms-phinit: Der Notfall-Sanitizer für Inhalte arbeitet DOM-basiert mit Allowlist. Bilder und Quellenlinks bleiben sichtbar (zuvor verschwanden Einzelbilder), `javascript:`-Adressen und Event-Attribute werden entfernt.
- Editor: Links und Bildquellen werden nur als HTTP(S)-Adresse angenommen, Links aus der Formatierungsleiste erhalten `rel="noopener noreferrer"`. Der Cache des HTML-Purifiers wird über eine neue Definitionsrevision neu aufgebaut.
- Editor: Der letzte Fallback für ältere Inhalte gibt keine ungefilterten Fehler- oder Importfragmente mehr aus. Werte im Inline-Script werden als sichere JSON-Literale ausgegeben, der Metadaten-Abruf für Linkkarten sendet das CSRF-Token mit.

## [3.2.0] - 2026-05-24

### Hinzugefügt
- Beiträge: Themes können über `post_templates` eigene Beitrags-Templates mit Zusatzfeldern anbieten. Der Editor zeigt die Felder des gewählten Templates an und speichert nur befüllte Felder.

### Geändert
- Datenbank: Beiträge erhalten die Spalten `post_template` und `post_meta_json`.

## [3.1.x] - 2026-05-24

Zusammenfassung der Versionen 3.1.0 bis 3.1.2 (2026-05-23 bis 2026-05-24).

### Hinzugefügt
- Hub-Sites: Template-Profil `services` („Dienstleistungen“) für Dienstleistungs- und Landing-Hubs mit Beschriftungen, Schnelllinks, drei Einstiegsbereichen, Farbwerten und Startkacheln für Beratung, Microsoft 365 und Web-Plattformen. Es unterstützt Feature-Kacheln in voller Breite.
- Hub-Sites: Der Template-Editor steuert die Rundung der Karten (Zahl und Schieberegler) mit Live-Vorschau, beim Wechsel des Basis-Templates gilt dessen Standardwert. Einzelne Hub-Sites überschreiben den Wert mit `hub_card_radius`.

## [3.0.x] - 2026-05-23

Zusammenfassung der Versionen 3.0.0 bis 3.0.28 (2026-05-14 bis 2026-05-23). Das erste Release der Reihe schließt eine Sicherheitsprüfung des Cores ab (Protokolle, Plugin- und Update-Archive, ausgehende HTTP-Anfragen, Übersetzungspfad im Editor). Mit 3.0.11 kommt der blockorientierte Editor für Seiten und Beiträge.

### Hinzugefügt
- Editor: Die Oberfläche orientiert sich am WordPress-Blockeditor, mit Befehlsleiste, Block-Inserter, gruppierten Blockkarten und Breitenmodus. Rückgängig und Wiederholen stehen in der Befehlsleiste, Blöcke lassen sich per Drag & Drop umsortieren.
- Editor: Neue Blöcke und Formate: Einbettungen, Linkkarten, Anhänge, Hinweise, HTML, Akkordeon, Galerie, Checkliste, aufklappbare Details, Inline-Code, Unterstreichen, Spoiler und Markieren. Abstandsblöcke erlauben Höhen bis 200 px.
- Vorschau: Entwürfe und unveröffentlichte Inhalte sind im Frontend für angemeldete Autoren und Admins mit passender Berechtigung sichtbar, mit `noindex` und ohne Caching. Listen und Archive zeigen weiterhin nur Veröffentlichtes.
- Cron: Der Scheduler versteht Cron-Ausdrücke (Bibliothek `poliander/cron` 3.3.1). Bestehende Jobs laufen im bisherigen Intervall von 3600 Sekunden weiter.
- Mitglieder: Die Profilfeldverwaltung unterscheidet sichtbare und verpflichtende Felder, Benutzername und E-Mail-Adresse sind feste Pflichtfelder. Eigene Profilfelder mit Typ, Hinweistext und optionaler Pflicht werden als User-Meta gespeichert.
- Medien: Unter „Beitrags & Site Medien“ lassen sich in mehreren Zeilen Ersatzbilder vorbereiten und mit „Bild ersetzen“ gemeinsam austauschen. Die Prüfung auf fehlende Zuordnungen hat den eigenen Menüpunkt „Medien Check“.
- Medien: Die Option „Datumsordner Jahr/Monat/Tag anlegen“ legt beim Upload `JJJJ/MM/TT` an, ohne doppelte Verschachtelung.
- Performance: Die Browser-Cache-Dauer für öffentlich ausgelieferte Bilder lässt sich auf 3, 7 oder 31 Tage stellen (Standard 7 Tage). Der Wert gilt für `/media-file` und direkte `/uploads`-Bilder.
- Tabellen: Über den Filter `site_table_interactive_config` passen Themes Suche, Sortierung und Seitenaufteilung an, ohne das Markup zu ändern.

### Geändert
- Medien: Uploads über Mediathek, Editor und Beitragsbild bleiben unveränderte Originale, ohne erneutes Kodieren oder Verkleinern. WebP-Dateien entstehen nur bei aktiver WebP-Option als zusätzliche Variante.
- Medien: Uploads landen standardmäßig im gerade geöffneten Ordner. Die Beitragsbild-Auswahl filtert mit dem Präfix `ArtikelRahmen` (auch `ArtikelRahmen*`) und schneidet Treffer nicht mehr bei 250 ab.
- Editor: Editor.js 2.31.6 und alle Werkzeuge werden aus lokalen Dateien in fester Reihenfolge geladen. Das Spalten-Plugin bleibt vorerst deaktiviert.
- Editor: In der Seitenleiste stehen „Aktionen“ oben und die SEO-Karten einklappbar am Ende. Titel und Inhalt der Hinweisboxen lassen sich direkt formatieren.
- Editor: Bilder, Galerien, Abstände und Medienblöcke sehen im Frontend aus wie im Editor, die Admin-Vorschau übernimmt die Schriften des aktiven Themes. Das Stylesheet für Editor-Inhalte blockiert das Rendern nicht mehr.
- Admin: Buttons und Boxen haben höchstens 2 px Eckenradius, die meisten Seiten folgen dem Aufbau Kopfbereich, Werkzeugleiste, Inhalt. Meldungen bleiben bis zum Schließen sichtbar.
- Dashboard: Die Kennzahlen stehen in einer eigenen oberen Reihe, fehlgeschlagene Logins erscheinen als rotes Badge.
- Anmeldung und Benutzer laden nur noch benötigte Spalten statt `SELECT *`, Passwort-Hashes bleiben nach der Prüfung nicht im Benutzerobjekt. Die Benachrichtigungen erhalten den Index `idx_user_created`.
- Cron: Der Header `X-CMS-Cron-Token` ist der empfohlene Weg zur Übergabe des Cron-Tokens. Eine deaktivierte Mail-Warteschlange wird ohne Fehler übersprungen.

### Entfernt
- Medien: Die gespeicherten Filter (Presets und Permalink) der Medienbibliothek. Der Font Manager hat keine Vorschau-Karte mehr.

### Behoben
- Editor: Seiten und Beiträge zeigten nur „EditorJS Notfall-Fallback (DE)“, bestehende Inhalte brachten den Browser-Tab durch eine Endlosschleife zum Absturz. Die Werkzeugleiste zeigte Buttons für nicht vorhandene Blöcke.
- Editor: Abstandshöhen und Überschriften-Anker für das Inhaltsverzeichnis gingen im Frontend durch den HTML-Filter verloren, Abstands- und Ausrichtungsänderungen wurden nicht als Änderung erkannt. Unter dem Inhaltsbereich entstand eine mehrere tausend Pixel hohe Leerfläche.
- Admin: Zurückgebliebene Overlays nach geschlossenen Dialogen blockierten alle Klicks. Die Auswahl der Cache-Dauer für Medien löste einen TypeError aus.
- Medien: Nach dem Wechsel von Beitrags- oder Seitenbildern lieferte der Webserver 403. Öffentliche Uploads und ihre Varianten erhalten lesbare Rechte, Bildauswahl und Editor-Uploads liefern direkte `/uploads/...`-Adressen; private Mitglieder-Uploads bleiben eingeschränkt.
- Medien: Dasselbe Titelbild für mehrere Beiträge erzeugte jedes Mal eine Kopie. Identische Dateien werden über Größe und SHA-256 erkannt und wiederverwendet.
- Apache: Unzulässige `<Directory>`-Blöcke und `php_value`-Angaben in der `.htaccess` führten unter PHP-FPM oder CGI zu Fehler 500. Minifizierte Theme-Dateien und lokale Schriften werden wieder mit korrekten MIME-Typen ausgeliefert.
- Installer: HTTPS hinter einem Reverse Proxy wird erkannt, Installation und Update schreiben die aktuelle Vorlage für `config.php`.
- Cron: Bei unvollständiger Konfiguration lieferte der Cron die HTML-Seite des Installers. Mails aus Kommentaren, `cms_mail()` und dem Kontaktformular laufen über `cms_cron_mail_queue`.
- Tabellen: Der HTML-Filter entfernte `<caption>`. Die Seitenaufteilung im Frontend zeigt 20 Zeilen je Seite und erscheint erst ab mehr als 20 Zeilen, die Werkzeugleiste nur bei aktiver Suche.
- Passwort-Reset: Bestehenden Installationen fehlte die Tabelle `password_resets`, das Zurücksetzen scheiterte.
- Protokolle: Die Unterseiten unter `/admin/logs/` endeten auf der 404-Seite. „Mein Profil“ im Avatar-Menü führt wieder zu `/member/profile`.
- Sicherheits-Audit: HSTS-Header von Apache oder Proxy werden erkannt. Die Route `/order` beachtet die Modulschalter für Abos und Bestellprozesse.
- Barrierefreiheit: Passwortfeld und „Passwort vergessen“ sind für Screenreader getrennt, Meta-Pixel-Bilder erhalten `alt=""`, der Iframe des Google Tag Managers einen Titel.

### Sicherheit
- Caching: Seiten für angemeldete Nutzer konnten in öffentlichen Caches landen und anonymen Besuchern ausgeliefert werden. Bei Login-, MFA- oder Geräte-Sitzung sendet der Router `private, no-store` und keine 304-Validatoren.
- Protokolle: Datenbank-, Audit-, Debug-, Installer-, Cache- und Fatal-Error-Logs entfernen eingebettete Geheimnisse und Steuerzeichen. Das Passwort des ersten Admins steht nur noch in der einmaligen Zugangsdatei, nicht im Error-Log.
- Admin: Fehlermeldungen und Fehlerberichte maskieren sensible Angaben, die Ausgabe per `print_r()` entfällt. Verbindungsfehler der Datenbank werden nach außen allgemein gemeldet.
- Plugins: Hochgeladene ZIP-Archive werden vor dem Entpacken auf Pfade, Ordnername, Hauptdatei, symbolische Links, Eintragsanzahl und Gesamtgröße geprüft und in einem Zwischenverzeichnis gescannt.
- Updates und Backups: Plugins und Themes werden nur in eigene Unterordner installiert. Archive dürfen keine symbolischen Links oder Pfade außerhalb des Zielordners enthalten und unterliegen Grenzen für Einträge und Größe.
- HTTP-Client: Nur HTTP und HTTPS, keine Adressen mit Zugangsdaten, geprüfte Ports und begrenzte Antwortgröße. Die verbundene IP wird nach der Anfrage erneut gegen private und reservierte Netze geprüft.
- Editor: KI-Übersetzungsanfragen gehen nur an Endpunkte der eigenen Domain, mit Zeitlimit und Größengrenze. Der Server prüft Editor-Daten auf gültiges JSON, Blockanzahl und erlaubte Blocktypen.
- Datenbank: Schema-Anpassungen zur Laufzeit akzeptieren nur erwartete Tabellen, Spalten und Definitionen.
- Uploads: Über das Web werden nur echte hochgeladene Dateien angenommen, Endungen wie `phar`, `shtml`, Shell-, CGI-, ASP-, JSP- und WAR-Dateien sind gesperrt. Private Laufzeitverzeichnisse sind per Rewrite-Regel gesperrt.
- Cookies: Session- und Geräte-Cookies verwenden durchgängig `SameSite=Strict`. Der Web-Cron sendet Header gegen Caching, Referrer und Indexierung.

## [2.9.x] - 2026-05-14

Zusammenfassung der Versionen 2.9.0 bis 2.9.788 (2026-04-07 bis 2026-05-14).

### Hinzugefügt
- Anmeldung: Login, Registrierung und Passwort-Reset laufen über eigene Core-Routen und funktionieren unabhängig vom aktiven Theme. Unter „CMS Loginpage“ lassen sich Branding, Farben, Formulartexte, Footer-Links, Rechtsseiten, Passkey-Anzeige, Reset-Mail-Vorlagen und Link-Ablaufzeit einstellen.
- AI Services: Neuer Admin-Hauptbereich mit Dashboard, Übersetzung und Einstellungen für Provider, Feature-Schalter, Kontingente und verschlüsselte Provider-Secrets. Editor.js-Inhalte lassen sich per Ollama oder Azure AI von Deutsch nach Englisch übersetzen, zum Testen gibt es den lokalen Provider `mock`.
- AI Services: Vorschläge erscheinen vor der Übernahme immer als Vorschau mit Gegenüberstellung zur englischen Fassung. Das Dashboard zeigt Nutzung, Erfolgsquote, Budgets und die letzten Läufe; Prompt-Vorlagen je Bereich liegen unter `ai.prompts`.
- Seiten und Beiträge: Deutsche und englische Fassung werden in getrennten Bearbeitungsansichten gepflegt und unabhängig voneinander gespeichert. „DE nach EN kopieren“ übernimmt Inhalt und Kurzfassung, Titel und Slug der englischen Fassung bleiben unberührt.
- Seiten und Beiträge: Vor relevanten Änderungen entsteht eine Revision (Titel, Slugs, Inhalte DE/EN, Status, bei Beiträgen auch Kategorie, Tags und Veröffentlichungszeitpunkt). Der Editor vergleicht die letzten Revisionen mit dem aktuellen Stand, ohne alte Inhalte zurückzuschreiben.
- Beiträge: Kategorien und Tags lassen sich gesammelt löschen, bei zugeordneten Beiträgen mit Pflicht-Ersatz. Ändert sich ein Kategorie- oder Tag-Slug, legt das CMS eine Archiv-Weiterleitung an, die auch im Editor angezeigt wird.
- Kommentare: Die Moderation filtert nach Autor, E-Mail, Text, Beitragstitel, Autorentyp und verwaisten Kommentaren; Filter bleiben nach Aktionen erhalten. Der Kommentartext lässt sich zwischen Ausschnitt und Volltext umschalten.
- Dashboard: Jeder Admin blendet Bereiche und Arbeits-Widgets ein oder aus, legt Favoriten fest und sortiert per Drag-and-drop oder Auf-/Ab-Schaltflächen; neue Ansichten starten aus einer Rollenvorlage. Neue Widgets zeigen unter anderem Redaktions-Pipeline, Kommentar-Moderation, aktive Sessions und Sicherheitslage.
- Medien: Der Bereich „Medien → Beitrags & Site Medien“ listet alle als Beitrags- oder Seitenbild verwendeten Dateien mit Verwendungsnachweis. Ein dort ersetztes Bild übernehmen alle verknüpften Beiträge und Seiten automatisch.
- Medienbibliothek: Pro Datei ist sichtbar, in welchen Beiträgen und Seiten sie eingebunden ist, mit Filter nach eingebunden oder ungenutzt. Weitere Filter (Dateityp, Endung, Größe, Änderungszeitraum) lassen sich als persönliche Vorlage speichern und als Link weitergeben.
- Medienbibliothek: Sammelaktionen für Kategorien, Tags und Alt-Texte. Prüfansichten zeigen identische Dateien (SHA-256), seit 30 bis 365 Tagen ungenutzte Medien sowie Inhalte ohne oder mit defektem Beitragsbild; gelöscht wird nichts automatisch.
- Coverbilder: Die Auswahl für Seiten- und Beitragscover zeigt nur Dateien mit dem Präfix `ArtikelRahmen_`. Hochgeladene Coverbilder heißen automatisch `ArtikelRahmen_<slug>.<endung>`, der normale Medienpicker im Editor bleibt unverändert.
- Benutzer und Gruppen: Live-Tester für die Passwort-Richtlinie, Rollenvergleich mit den abweichenden Capabilities, Sammelaktionen für Gruppen (aktivieren, deaktivieren, Paket zuweisen oder entfernen, löschen) und die letzten Login- und Sicherheitsereignisse im Benutzerprofil.
- Benutzer und Gruppen: Vor einem Rollenwechsel zeigt der Editor, welche Capabilities, Member-Bereiche und Plugin-Widgets sich ändern; Listen zeigen aktive Pakete und fällige Verträge.
- Member-Dashboard: Vorschau der gespeicherten Konfiguration, speicherbare Widget-Reihenfolge, Onboarding-Kennzahlen mit Abschlussrate und eine Vorschau, wie sich geänderte Profilfelder auf bestehende Konten auswirken.
- Aboverwaltung: Hinweise auf auslaufende und überfällige Mitgliedschaften nach `notification_before_expiry`, CSV-Exporte für Bestellungen und Paketnutzung (geschützt gegen Formel-Injection) sowie eine Historie je Bestellung und Paket.
- SEO: Snippet-Vorschau für Google Desktop, Google Mobil und Social Media, auch für Startseite, Blog- und Taxonomie-Archive. Der Editor gibt nicht blockierende Hinweise zu Title, Description, H1, Keyphrase und Alt-Texten und markiert lokale Meta-Werte, die nur den Standard wiederholen.
- SEO: Bericht über defekte interne Links aus Inhalten, Sitemap, Weiterleitungen und 404-Monitor, mit Aktualisierung per Cron und Ignorierliste. Das SEO-Dashboard zeigt Trendkarten für SEO-Score, 404-Pfade und Weiterleitungen.
- Performance: Cache-Leerung und Datenbankwartung zeigen vorher einen Probelauf mit den Auswirkungen. Vor dem Leeren entsteht eine Sicherung des Datei-Caches, vor `OPTIMIZE TABLE` und `REPAIR TABLE` ein Datenbank-Backup; beides lässt sich zurückspielen.
- Performance: Historie der ausgeführten Maßnahmen und Kapazitätsprüfung (freier Speicher, Last, laufende Hintergrundjobs) vor Optimierungsläufen. WebP- und Thumbnail-Erzeugung für vorhandene Bilder läuft in kleinen Paketen mit Fortschritt, Abbruch und Rücksicherung.
- Sicherheit: Neue Firewall-Regeln können zuerst im Simulationsmodus laufen und protokollieren Treffer nur. Profile für Entwicklung, Staging und Produktion zeigen die Abweichung zur aktuellen Konfiguration und lassen sich übernehmen; eine Firewall-Diagnose zeigt Regeln und Block-Protokoll.
- Sicherheit: Mail-Alarm bei Schwellenwerten für Login-Fehlversuche, AntiSpam-Spitzen und Firewall-Blocks. Die Prüfung läuft stündlich, eine einstellbare Sperrzeit verhindert wiederholte Mails.
- Recht: Versionierte Vorlagen für Impressum, Datenschutzerklärung, Widerrufsbelehrung und AGB-Gerüst für Deutschland, Österreich, die Schweiz und ein neutrales DACH-Profil. Datenschutzanfragen erhalten eine 30-Tage-Frist mit Warnfenster, Überfällig-Markierung und Eskalation per Mail.
- Diagnose: Warnzentrale für aktive Hinweise aus Performance, Sicherheit, Diagnose, Updates und Recht, mit Ignorieren samt Begründung oder Wiedervorlage. Trendverläufe über 24 Stunden, 7 und 30 Tage für Antwortzeit, Speicherplatz und Cron; Diagnoseberichte als ZIP mit geschwärzten Zugangsdaten.
- System: Vor Core-, Theme- und Plugin-Updates prüft das CMS PHP- und Datenbankversion, Erweiterungen, freien Speicher und Schreibrechte; blockierende Befunde verhindern das Update. Theme-Updates lassen sich unter „Updates“ installieren, die Update-Historie nennt Benutzer mit Namen und Rolle.
- Backups: Sicherungen lassen sich herunterladen, wiederherstellen und prüfen (Prüfsummen, SQL-Dump, Probelesen wichtiger Tabellen). Optional läuft ein Probelauf der Wiederherstellung in eine temporäre Datenbank mit Vergleichsbericht.
- Themes & Design: Die Font-Nutzungsanalyse zeigt lokal aktive, nur lokal vorhandene, extern geladene und ungenutzte Schriften. Landing-Page-Plugins können Header, Inhalt oder Footer der Startseite ersetzen.

### Geändert
- Module: SEO, Sicherheit, Recht, Performance und AI Services sind eigene Core-Module und lassen sich unter „System → Module“ abschalten. Abgeschaltete Module verschwinden aus der Navigation und laden ihre Assets nicht; der Installer übernimmt die Modulauswahl.
- Englische Adressen folgen durchgehend dem Schema `/en/<slug>` bzw. `/en/blog/<slug>`. Alte Pfade mit angehängtem `/en` werden weitergeleitet.
- Logs liegen im Verzeichnis `logs/` neben `index.php`. PHP-Fehler werden auch ohne Debug-Modus protokolliert (`display_errors` bleibt aus), Core-Fehler laufen über Logger-Kanäle mit Kontextdaten.
- Update: Die bestehende Konfigurationsdatei wird gesichert und mit der aktuellen Struktur (LDAP, JWT, SMTP, HSTS, Session- und Login-Limits, Log-Pfad) neu geschrieben. Vorhandene Werte bleiben erhalten.
- Sessions: Die Timeouts aus den Performance-Einstellungen gelten für Session-Prüfung, Remember-Me-Cookie, `session.gc_maxlifetime` und die Bereinigung von Dateisessions. Bisher galten feste 8 Stunden bzw. 30 Tage.
- Systemvoraussetzungen: Admin, Kommentare, Marketplace, Hub-Sites und Cron laufen auch ohne die PHP-Erweiterung `mbstring`. Für Entwickler gibt es den UTF-8-sicheren Kürzungshelfer `cms_truncate_text()`.
- Datenbankschema: Neue Daten für Beitragsrevisionen sowie SEO- und Monitoring-Trends (u. a. Tabelle `seo_dashboard_trends`). `audit_log` kennt den Schweregrad `error`, bestehende Installationen werden zur Laufzeit migriert.
- Admin: Links und Formularziele verwenden relative Pfade statt `SITE_URL` und bleiben hinter Proxys oder unter anderen Hostnamen auf dem aktuellen Host. Formulare leiten nach dem Speichern per HTTP 303 weiter und sperren Doppelklicks.
- SEO: Das SEO-Audit lädt standardmäßig die 1.000 zuletzt geänderten Seiten bzw. Beiträge (höchstens 5.000) und bleibt bei großen Installationen schnell. 404- und Weiterleitungsstatistiken zählen alle Einträge statt nur der ersten 200.

### Entfernt
- Admin-Dokumentation: Der Abgleich mit GitHub (ZIP-Download, API-Fallback, Sync-Aktion) ist entfernt. Die Ansicht liest nur noch das lokale Dokumentverzeichnis.
- Performance: Der Schalter „GZIP/Brotli-Auslieferung“ hatte keine Wirkung und ist entfernt. Die Server-Kompression wird nur noch angezeigt.
- Medien: Die Option „Login für Upload erforderlich“ ist entfernt, Uploads verlangen immer eine Anmeldung. Bildauswahl und Remote-Import im Editor bieten SVG und AVIF nicht mehr an.
- Externe Dienste: reCAPTCHA wird nicht mehr angeboten, externe QR-Code-Dienste für MFA sind entfernt. Editor.js lädt die externen Embed- und Columns-Bundles nicht mehr, bestehende Embeds erscheinen als Link.

### Behoben
- Login: MFA-Benutzer flogen nach der Bestätigung aus der Anmeldung, Remember-Me ging verloren, und Logins über das Default-Theme endeten anonym auf der Startseite. Nach einer Neuinstallation räumt der Login Installer-Sessions und alte Domain-Cookies auf.
- Seiten und Beiträge: Englische Inhalte wurden nach dem Einfügen oder spätem Öffnen des EN-Editors leer gespeichert, und der Sprachwechsel löste ungewollt ein Speichern aus. Speichern ohne Editor.js funktioniert wieder.
- Editor.js: Bilder aus der Zwischenablage blieben im Ladezustand hängen oder wurden als defekte Originaldatei gespeichert. Der Bildtyp wird jetzt am Dateiinhalt erkannt, eingefügte Bilder erscheinen auch im Frontend und landen im Ordner des Beitrags bzw. der Seite.
- Medienbibliothek: Eingebundene Bilder galten als ungenutzt, wenn der Inhalt eine WebP- oder Thumbnail-Variante nutzte oder das CMS in einem Unterverzeichnis lief. Vorschauen für JPG, PNG, GIF, BMP und ICO fehlten.
- Medien: Die Medien-Einstellungen wirkten nicht. Ordner nach Jahr und Monat, Dateinamensregeln, Maximalmaße, Thumbnails (`-small`, `-medium`, `-large`, `-banner`) und WebP-Varianten greifen jetzt bei Admin- und Member-Uploads.
- Gespeicherte Einstellungen ohne Wirkung greifen jetzt: Standardrolle und Standardpaket für neue Mitglieder, Social-Media-Standardwerte im Seitenkopf, Zahlungsarten und Steuersatz im Checkout, Member-Dashboard-Einstellungen, Font-Manager-Typografie und der Health-Check-Endpunkt.
- Fehlgeschlagene Schreibvorgänge (Einstellungen, Pakete, Landing Page, Menüs, Font Manager, Cookie-Manager) wurden als Erfolg gemeldet und zeigen jetzt einen Fehler. Veraltete Bearbeitungslinks zu gelöschten Einträgen öffnen kein leeres Neuformular mehr.
- MariaDB: Fehler bei der `ESCAPE`-Klausel im Sicherheitsprotokoll, bei `LIMIT` mit String-Parameter und bei Tabellenprüfungen sind behoben. Session-Statistiken laufen auch auf alten Datenbanken ohne `sessions.created_at`.
- Live-Fehler behoben: `Cannot redeclare class` bei doppelten Includes, `Class "PostsModule" not found` beim Speichern von Beiträgen, 403 beim Speichern der Dashboard-Ansicht, fehlende Fehlerseite bei Bootfehlern und HTMLPurifier-Warnungen zu HTML5-Elementen wie `figure`, `details` oder `video`.
- Backups brachen bei großen Datenbanken ab (Dumps werden jetzt gestreamt) oder meldeten fälschlich „Keine Berechtigung für diese Aktion.“. Logs und das 404-Protokoll lassen sich auch mit eingeschränkten Datenbankrechten leeren.
- SEO: 404-Einträge ließen sich nicht als Weiterleitung übernehmen. `/blog?category=` und `/blog?tag=` öffnen wieder das passende Archiv.
- Frontend: Freigegebene Kommentare erscheinen wieder unter Beiträgen, `allow_comments` wird beachtet. Hub-Sites können belegte Pfade wie `/contact` oder `/feed` nicht mehr als Slug verwenden.

### Sicherheit
- Firewall-Regeln für IPs, CIDR-Bereiche, User-Agents und Länder werden serverseitig durchgesetzt, Rate-Limit-Sperren landen in `security_log`. Admin- und API-Antworten senden `no-store` und `noindex`, Sessions `SameSite=Lax`; Gerätecookies bleiben ohne `COOKIE_DOMAIN` auf den Host beschränkt.
- AntiSpam (Honeypot, Mindestzeit, Linklimit, leerer User-Agent, Blacklist) gilt für Kommentare und Kontaktformulare. Audit- und Dateilogs schwärzen sensible Werte und neutralisieren eingeschleuste Zeilenumbrüche.
- Passwort-Reset: Begrenzung pro IP, Konto und Token, eine Mindestantwortzeit gegen Konto-Erkennung über die Laufzeit und `Referrer-Policy: no-referrer` auf Token-Seiten. Die Passwort-Richtlinie (mindestens 12 Zeichen mit Groß- und Kleinbuchstaben, Ziffer, Sonderzeichen) gilt auch beim Anlegen im Admin.
- Editor.js: Inline-HTML wird per Allowlist bereinigt, `javascript:`-URLs und Event-Attribute fallen weg, Raw-Blöcke werden beim Speichern und bei der Ausgabe bereinigt. Admin-Skripte bauen Inhalte über DOM-Knoten statt `innerHTML` auf (DOM-XSS).
- Uploads: Dateinamen folgen einer Allowlist ohne Mehrfachendungen wie `bild.php.jpg`, versteckte Namen wie `.htaccess` und Endungswechsel beim Umbenennen sind gesperrt. Beitrags- und Seitenbilder akzeptieren nur JPG, PNG, GIF, WebP, BMP und ICO.
- Backup-Downloads nutzen kurzlebige Download-Token per POST statt Dateinamen in der URL, der Pfad wird gegen das Backup-Verzeichnis geprüft. `Location`-Header akzeptieren nur interne Pfade.
- Themes: Der Theme-Explorer folgt keinen Symlinks in gesperrte Bereiche, eingebettete Customizer werden vor dem Laden auf Syntaxfehler und Aufrufe wie `eval` oder `exec` geprüft. Installation und Löschung sind gegen Symlinks und parallele Läufe abgesichert.
- Updates und Marketplace akzeptieren nur HTTPS-Adressen ohne Zugangsdaten, fremde Ports und Fragmente.
- Rechte: Bestellungen, Pakete, Abo-Einstellungen und Sicherheitsbereiche verlangen `manage_settings`, Rollen und Gruppen `manage_users`, die Beitragsverwaltung `edit_all_posts`. Capability-Prüfungen nutzen die Rollenmatrix, Änderungen an Rollen und Rechten laufen in Transaktionen.
- Admin, Medien-API und Fehlerberichte geben keine internen Exception-Texte mehr aus, Details stehen nur im Serverlog. Die Mail-Warteschlange entfernt CR/LF aus Betreff und Headern schon beim Speichern.
- Installer: Session-Cookies mit `HttpOnly`, `SameSite=Lax` und bei HTTPS `Secure`, CSRF-Schutz für alle Schritte und strengere Prüfung von Site-URL, E-Mail, Benutzername und Passwort. Neuinstallationen starten mit `cms-default` und übernehmen den Seitennamen als `site_title`.
- Externe Assets: Google Fonts nur noch als gewollter Fallback ohne aktive lokale Fonts, die CSP erlaubt nur die freigegebenen Font-Hosts. MD5 und SHA-1 sind in nicht-kryptografischen Pfaden durch SHA-256 ersetzt, der S3-Fallback signiert mit AWS Signature V4.

## [2.8.x] - 2026-04-04

Zusammenfassung der Versionen 2.8.0 bis 2.8.5 (2026-03-28 bis 2026-04-04).

### Hinzugefügt
- SEO: IndexNow-Konfiguration mit API-Schlüssel, Auswahl einer `.txt`-Schlüsseldatei im Webroot und Prüfung von Dateiname, Inhalt und öffentlicher Erreichbarkeit. Eine Detailansicht zeigt je Pfad-Kandidat Quelle, Status, gefundene Dateien und Fehlergründe.
- Medienbibliothek: Mehrere Dateien lassen sich gemeinsam löschen oder in einen Zielordner verschieben.
- Systemmonitor: Cron-Aufgaben lassen sich direkt im Admin starten, als Direktlauf, per HTTP-Loopback-Test oder über einen Ajax-Runner für Mail-Warteschlange und häufige Aufgaben.
- Editor.js: Sichtbare Werkzeugleisten im Seiten- und Beitragseditor sowie die Blöcke `Callout`, `Terminal`, `Code Tabs`, `Mermaid`, `API Endpoint`, `Changelog` und `Pros / Cons`.
- Editor.js: Block `Medien + Text` mit festem 30/70-Layout und eine Galerie mit 2, 3, 4 oder 6 Spalten, Auswahl aus der Mediathek, Mehrfach-Upload und Bildunterschriften.
- Landing Page: Die Feature-Karten sind aktualisiert und um mindestens sechs Themen ergänzt (Editor.js-Blöcke, Suche, Monitoring, Updates, DSGVO und Rechtstexte, Navigation und Weiterleitungen), für neue und bestehende Installationen.

### Geändert
- Medien: Aktionen in Medienbibliothek und Member-Medien liegen in kompakten Aktionsmenüs, Umbenennen und Verschieben laufen über Dialoge mit vorbereiteten Zielordnern.
- Mail: Der Anmeldemodus ohne OAuth2 heißt jetzt `credentials` statt `password`. Bestehende Konfigurationen funktionieren weiter.
- Default-Theme: Der Theme-Customizer lädt nur noch Konfiguration, Hilfsfunktionen und Teilvorlagen. Doppeltes HTML, JS und CSS entfällt, Inline-Styles und Inline-Handler sind reduziert.

### Behoben
- Beiträge: Veröffentlichte Beiträge erschienen im Admin als „geplant“, weil Datenbank-, PHP- und Browserzeit voneinander abwichen. Admin, öffentliches Routing und SEO-Kennzahlen nutzen dieselbe Sichtbarkeitslogik, geplante Beiträge zählen nicht mehr vorzeitig in Analytics, Sitemap und News.
- Beiträge: Die Beitragsliste blieb nach einer Änderung an den Status-Badges leer. Kategorienseite und Sammelaktionen waren durch Codereste blockiert.
- Hub-Sites verloren je nach Routing oder Sprachalias ihr komplettes Styling; `hub-sites.css` wird jetzt immer im Seitenkopf geladen.
- Menü-Editor: Interne Ziele ohne führenden Schrägstrich (`kontakt`, `unternehmen/team`), Elternpunkte ohne Ziel (`javascript:void(0)`) und Startseiten-Einträge mit leerer URL lösten den Fehler „gültige URL oder gültiger interner Pfad“ aus. Container-Punkte lassen sich zunächst leer anlegen.
- Theme-Editor: Eingebettete Customizer scheiterten mit „Sicherheitscheck fehlgeschlagen. Bitte erneut versuchen.“, weil das CSRF-Token doppelt geprüft wurde. Erfolgsmeldungen zeigten HTML-Entities wie `&amp;`.
- Landing Page: Ein deaktivierter Footer war nach dem Speichern wieder aktiv. Der Textmodus ohne Inhalt zeigt im Frontend einen Hinweis statt einer leeren Fläche.
- Suche: Das Löschen von Seiten und Beiträgen aktualisiert den Suchindex, Archive und Trefferlisten berücksichtigen mehrsprachige Felder.
- Cron: Hinweise und Diagnose erzeugen Befehle für `cron.php` im CMS-Webroot. Aktive Plugins, deren Dateien fehlen, werden als verwaist angezeigt.
- Medien: Unterordner in Member-Verzeichnissen (z. B. `member/user-1/fotos`) galten als Systemordner und hatten kein Aktionsmenü. Umbenennen und Verschieben öffneten den Dialog teils ohne Pfad, wenn der Auslöser in einem Dropdown lag.

### Sicherheit
- Feeds: Weiterleitungen werden Schritt für Schritt geprüft (Host, Ziel, Anzahl), cURL-Abrufe sind an die geprüfte DNS-Adresse gebunden (Schutz vor DNS-Rebinding). Feed-Caches liegen nur in festen Cache-Pfaden, Remote-Feeds nutzen den HTTP-Client des Core.
- IndexNow: Die Schlüsseldatei wird nur gelesen, wenn sie lesbar und klein genug ist. Andernfalls meldet die Prüfung einen Validierungsfehler.
- Member-Profile: `website`, `social` und `avatar` akzeptieren nur gültige HTTP(S)-Links bzw. erlaubte Medienpfade. Dashboard-Links, Farbwerte, Favoriten und Plugin-Widget-Daten werden vor der Ausgabe geprüft.
- Kontaktformular: Versand nur noch über `MailService` ohne `mail()`-Fallback und ohne vom Besucher gesteuerten Reply-To-Header. Eingaben werden getrennt bereinigt und für die Ausgabe maskiert.
- Cache-Signaturen nutzen Installations-Secrets statt eines fest eingebauten HMAC-Schlüssels.
- Plugin- und Theme-Marketplace lesen lokale Manifeste nur innerhalb des Katalogverzeichnisses und größenbegrenzt; der Update-Service lädt lokale Marketplace-Manifeste nicht mehr nach. Remote-Medienimporte nutzen ein geprüftes Temp-Verzeichnis.
- Weiterleitungen: Nach dem Login landen Benutzer immer auf `/member`, vom Benutzer übergebene Rücksprungziele werden ignoriert. Kommentar-Weiterleitungen nutzen nicht mehr den Referrer, der `Location`-Header enthält nur interne Pfade.
- Fehlerausgabe: Fatale Fehler zeigen auch im Debug-Modus nur die allgemeine Fehlerseite. REST-API, Checkout und Medienauslieferung antworten mit allgemeinen Meldungen und protokollieren Details nur serverseitig.
- `X-Frame-Options` steht auf `DENY`, passend zur CSP `frame-ancestors 'none'`.
- WordPress-Importer: Statusmeldungen und Dialoge entstehen ohne `innerHTML` (DOM-XSS).
- Indexing und Theme-Customizer lesen Dateien nur über kanonische Pfade. `theme.json` wird nur aus tatsächlich vorhandenen Theme-Verzeichnissen geladen.
- Hub-Sites: Der HTML-Filter hat das Profil `hub`. Hub-Site-Inhalte im Seiten-Template von cms-phinit laufen über dieses Profil und behalten die benötigten Elemente (`section`, `article`, `nav`) samt CSS-Klassen.

## [2.7.x] - 2026-03-27

Zusammenfassung der Versionen 2.7.00 bis 2.7.375 (2026-03-25 bis 2026-03-27). Die Reihe besteht überwiegend aus Umbauten der Admin-Einstiegsseiten mit strengeren Rechte- und Eingabeprüfungen; neu sind die Verwaltung der Kernmodule und das frei pflegbare Badge der Landing Page.

### Hinzugefügt
- System > Module: Verwaltung für integrierte Kernmodule (Abo-Core, Limits, Member-Abo-Bereich, Admin-Unterbereiche) mit Abhängigkeiten und Abgleich alter Einstellungen. Deaktivierte Abo-Bereiche verschwinden aus Sidebar, Dashboard und Member-Bereich und sind auch technisch abgeschaltet.
- Landing Page: Der Header-Tab hat ein frei pflegbares Badge-Feld (etwa „Beta“ oder „Neu“) statt der festen Versionsnummer. Ohne Text erscheint kein Badge; bestehende Installationen übernehmen zunächst die bisherige Versionsanzeige.
- Marketplace für Plugins und Themes: Kennzahlenkarten, Suche, Statusfilter und ein Hinweis bei leerer Trefferliste.
- Plugin-Marketplace: Die Seite zeigt, woher der Katalog stammt (Remote, Cache, lokal oder keine Quelle), bei Cache-Nutzung mit Stand und Alter. Erlaubte Hosts sowie Manifest- und Archivgrenzen stehen über der Suche.
- Theme-Explorer: Warnung beim Verlassen der Seite mit ungespeicherten Änderungen. Der Editor-Kopf zeigt Dateiendung, Dateigröße und ob die Datei bearbeitet werden darf.
- Font-Manager: Hinweisblock mit Scan-Grenzen, übersprungenen Dateien, erlaubten Hosts und Größenlimits für Downloads. Neben den Scan-Kennzahlen stehen Quelle und Zeitpunkt des Scans.
- Theme-Editor: Fehlt die Customizer-Datei oder ist sie unsicher, nennt die Seite Ursache, Theme-Slug und den erwarteten Dateipfad.

### Geändert
- Admin-Seiten: Fast alle Einstiegsseiten (Seiten, Beiträge, Benutzer, Gruppen, Medien, Kommentare, Backups, Firewall, Mail, Rechtstexte, Cookie-Manager, Marketplace, Plugins, Themes und weitere) nutzen eine gemeinsame Seitenhülle für Zugriffsprüfung, CSRF, Meldungen und Weiterleitung nach dem Absenden.
- Admin-Seiten: Reine POST-Endpunkte wie der Fehlerbericht und reine Weiterleitungsseiten nutzen jeweils eine eigene gemeinsame Hülle statt eigener Hilfsfunktionen.
- Admin-Seiten: Inline-Skripte und `onclick`-, `onchange`- und `confirm()`-Handler sind aus den Ansichten in eigene Skriptdateien verschoben (Benutzer, Rollen, Gruppen, Tabellen, Menüs, Hub-Sites, Kommentare, Plugins, Seiten, Cookies, DSGVO-Anträge, Updates, Medien, Schriften, Rechtstexte, Theme-Explorer). Das ist Voraussetzung für eine strikte Content-Security-Policy.
- Admin-Seiten: Hinweis- und Statusboxen in SEO, Member-Dashboard, System, Updates, Medien, Schriften, Rechtstexten und Abo-Einstellungen nutzen eine gemeinsame Vorlage. Die SEO-Unternavigation verwendet die allgemeine Abschnittsnavigation.
- Unterseiten von SEO, Performance, System-Monitor und Member-Dashboard sowie Redirect-Manager und 404-Monitor laden nur noch die Daten ihres Abschnitts statt des kompletten Datensatzes. Route, Ansicht und Titel jeder Unterseite kommen aus einer festen Abschnittsliste.
- Dashboard: Die Statistiken werden pro Aufruf nur einmal berechnet und für die Hinweisliste wiederverwendet.
- Updates: Nach einer manuellen Prüfung übernimmt die Folgeseite das Ergebnis, statt Core, Plugins und Themes sofort erneut abzufragen.
- Plugin- und Theme-Marketplace installieren Pakete über den `UpdateService` mit Staging-Verzeichnis, Integritätsprüfung und Rollback, wie bei regulären Updates. Der eigene ZIP-Entpackweg der Marketplace-Module entfällt.
- Marketplace: Automatische Installation wird nur angeboten, wenn `requires_cms` und `requires_php` zum System passen. Inkompatible Pakete bleiben sichtbar.
- Plugin-Marketplace: Der Remote-Katalog wird mit Ablaufzeit in den Einstellungen zwischengespeichert und bei Ausfall des Katalogservers als Ersatz genutzt. Nach einer Installation nennt die Meldung Zielpfad und Ergebnis der SHA-256-Prüfung.
- Font-Manager: Ergebnisse des Theme-Scans werden je Theme gespeichert und für Sammeldownloads wiederverwendet; Änderungen an Schriften verwerfen den gespeicherten Scan. Der Scan ist nach Dateianzahl, Einzelgröße und Gesamtvolumen begrenzt und überspringt versteckte Verzeichnisse.
- Font-Manager: Beim Speichern der Typografie-Einstellungen werden vorhandene Schlüssel einmal vorgeladen statt je Option mit `COUNT(*)` abgefragt.
- Theme-Explorer: Der Dateibaum ist nach Dateianzahl, Verzeichnisgröße und Tiefe begrenzt. Verzeichnisse wie `vendor`, `node_modules` und `dist` werden ausgelassen und können nicht bearbeitet werden.
- Theme-Explorer: Zu große oder schreibgeschützte Dateien öffnen nur lesend, der Speichern-Knopf ist dann deaktiviert.
- Medien, Plugins, Themes, Hub-Sites und Theme-Marketplace lesen Kategorien, aktive Plugins, Theme-Metadaten, Zusatzdomains und Katalogdaten nur einmal pro Aufruf. Beim Speichern einer Hub-Site entfällt der wiederholte Durchlauf aller Hub-Sites je Zusatzdomain.
- Medien-Upload: Dateinamen, Dateianzahl und Gesamtgröße pro Upload sind begrenzt. Viele Fehler bei einem Upload werden zu einer kurzen Meldung zusammengefasst.
- Site-Tabellen: Name, Beschreibung, Spalten, Zeilen und Zellgrößen werden beim Speichern strenger geprüft; übergroße Daten werden schon im Browser abgefangen. Nach einem Speicherfehler kehrt die Seite in den Editor zurück.
- Formulare zeigen Eingabegrenzen direkt am Feld an: Benutzer (Passwort, Benutzername, Feldlängen), Medien-Einstellungen, Bibliotheksfilter, Medienkategorien und Typografie.
- Speicher-, Installations- und Löschknöpfe in Plugin-Marketplace, Theme-Explorer (auch bei Strg+S), Font-Manager, Rechtstexten und Gruppenverwaltung sind während der Verarbeitung gesperrt (`aria-disabled`). Doppelte Absendungen sind nicht mehr möglich.
- Medien, Theme-Explorer, Font-Manager, Rechtstexte und Plugin-Marketplace liefern Fehler mit strukturierten Angaben (`details`, `error_details`, `report_payload`), die sich als Fehlerbericht weitergeben lassen.
- Medien-Einstellungen: Ein Speichern ohne Änderung wird als Bestätigung der bisherigen Werte gemeldet statt als unklare Nicht-Änderung.

### Entfernt
- CookieConsent, FilePond, elFinder und SimplePie werden zur Laufzeit nicht mehr verwendet. Consent-Banner, Medienauswahl, Member-Uploads und Feed-Auswertung laufen über eigene Implementierungen von 365CMS.
- Die Weiterleitungsseiten für Auskunfts- und Löschanträge enthalten keinen alten Formular- und Modulcode mehr und leiten nur noch auf `/admin/data-requests` weiter.

### Behoben
- Seiten und Beiträge: Fatal Error beim Erzeugen der Editor- und Medien-Tokens, weil der Import von `CMS\Security` fehlte.
- Backups: Fatal Error durch den nicht vorhandenen Aufruf `Logger::channel()`. Die Paketverwaltung der Abos konnte im Fehlerfall aus demselben Grund abbrechen.
- Einstellungen: Eine fehlerhaft erzeugte `config/app.php` konnte aktiv werden. Die Datei wird jetzt vor dem Austausch auf gültige PHP-Syntax und die erwarteten Inhalte geprüft.
- Medienbibliothek: Umbenennen und Verschieben von Dateien und Ordnern blieb ohne Wirkung. Beides läuft jetzt als Formularaktion bis in den Mediendienst, im Admin und im persönlichen Upload-Bereich der Mitglieder.
- Medienbibliothek: Löschen von Dateien und Ordnern funktionierte nicht, wenn das Medien-JavaScript nicht geladen war. Gelöscht wird jetzt über normale Formulare mit Rückfrage.
- Member-Medien: Ordnernavigation mit Breadcrumbs sowie Löschen von Dateien und Ordnern funktionieren wieder; nach einer Aktion bleibt der aktuelle Ordner geöffnet.
- Medien-Einstellungen: Dateinamen- und Thumbnail-Einstellungen wurden unter veralteten Schlüsseln gespeichert.
- Gruppenverwaltung: Die Dialoge für neue und bearbeitete Gruppen wurden nicht zuverlässig befüllt, Speichern und Löschen gingen teils an die falsche Adresse.
- Benutzer: Scheiterte das Anlegen eines Benutzers, erschien nur eine allgemeine Meldung. Ausnahmen werden jetzt protokolliert, eine fehlende Benutzer-ID gilt als Fehler.
- Kommentare: Beitragslinks in der Moderation nutzten fest `/blog/{slug}` und zeigten bei anderer Permalink-Struktur ins Leere. Sie folgen jetzt der eingestellten Struktur.
- Plugins: Beim Löschen wurden Uninstall- und Delete-Hooks übergangen. Das Löschen läuft wieder über den `PluginManager`; Theme-Löschungen entsprechend über den Theme-Manager.
- Rechtstexte: Nach einem Validierungsfehler sprangen Formularinhalte und Seitenzuordnungen auf den gespeicherten Stand zurück. Die Eingaben bleiben jetzt erhalten.
- Font-Manager: Überschrift- und Textschrift lassen sich nur noch aus tatsächlich verfügbaren Schriften wählen. Schriftgröße und Zeilenhöhe müssen Zahlen sein, zu lange Google-Font-Namen werden abgewiesen statt still gekürzt.
- Font-Manager: Schlug ein Self-Hosting-Download beim Schreiben von CSS oder Einstellungen fehl, blieben bereits geladene Dateien liegen. Sie werden jetzt wieder entfernt.
- Marketplace: Fiel der Remote-Katalog aus und wurde der lokale Index genutzt, gab es keinen Hinweis. Die Seite meldet die verwendete Quelle jetzt.
- Marketplace: Doppelte Katalogeinträge und kollidierende Slugs in Plugin- und Theme-Manifesten werden verworfen. Zu lange Plugin-Slugs werden mit Fehlermeldung abgewiesen statt still gekürzt.

### Sicherheit
- Consent-Banner, Medienintegration im Admin und Member-Dashboard: Fehlende Maskierung und DOM-XSS-Stellen behoben. Das Consent-Cookie wird mit `Secure`-Flag gesetzt, der Feed-Cache verwendet keinen `sha1`-Schlüssel mehr.
- Admin-Rechte: Performance, System-Monitor, Landing Page, Menü-Editor, Redirect-Manager, 404-Monitor, Rechtstexte, Font-Manager und Design-Einstellungen verlangen `manage_settings`, Medienänderungen `manage_media`, statt nur einer allgemeinen Admin-Prüfung.
- Admin-Rechte: SEO, Mail-Einstellungen, Backups und Member-Dashboard trennen Lese- und Schreibrechte je Unterseite. Der Theme-Explorer verlangt zum Speichern Schreibrechte; das Rechtstexte-Modul prüft die Berechtigung zusätzlich selbst.
- Admin-Formulare: Jede Seite nimmt nur noch Aktionen aus einer festen Liste an, auf Unterseiten nur die dort erlaubten. IDs, Statuswerte, Bulk-Auswahl und Tabs werden vor der Verarbeitung geprüft; Medien und Rechtstexte reichen nur die zur Aktion gehörenden Felder weiter.
- DSGVO-Anträge: Auskunfts- und Löschanträge werden nur verarbeitet, wenn die ID zum jeweiligen Antragstyp gehört.
- Fehlerberichte: Felder und JSON-Daten sind in Länge und Tiefe begrenzt und von Steuerzeichen bereinigt. `source_url` wird nur als interne Adresse derselben Website angenommen; der Dienst prüft die Daten zusätzlich selbst.
- Marketplace: Remote-Adressen für Katalog, Manifeste und Downloads werden nur als HTTPS zu erlaubten Hosts zusammengesetzt; Port, Zugangsdaten und Steuerzeichen werden geprüft.
- Plugin-Marketplace: Der Slug einer Installation muss im aktuell geladenen Katalog stehen, veraltete oder manipulierte Werte werden abgewiesen. Automatische Installation verlangt eine erlaubte Archivendung und sperrt übergroße Pakete.
- Theme-Marketplace: Lokale Manifestpfade dürfen das Katalogverzeichnis nicht verlassen, übergroße Manifeste werden abgewiesen. Archive mit zu vielen Einträgen, Steuerzeichen in Namen oder zu großer entpackter Gesamtgröße werden vor dem Entpacken verworfen.
- Font-Manager: Beim Löschen werden Font- und CSS-Dateien nur innerhalb von `uploads/fonts/` aufgelöst. Ein Pfad aus der Datenbank kann keine Dateien außerhalb mehr löschen.
- Font-Manager: Google-Font-Downloads nehmen nur eine begrenzte Zahl von Dateien bis zu einem Gesamtvolumen an, normalisieren die lokalen Dateinamen und prüfen den Dateikopf auf WOFF, TTF oder OTF.
- Medien-Upload: Unvollständige oder manipulierte `$_FILES`-Strukturen werden verworfen, angenommen werden nur echte temporäre Upload-Dateien.
- Member-Medien: Aktionen im persönlichen Upload-Bereich bleiben auf das eigene Wurzelverzeichnis beschränkt.
- Fehlermeldungen in Font-Manager, Systeminfo und Diagnose sowie beim Aktivieren von Plugins zeigen keine rohen Exception-Texte mehr an. Die Details landen im Log.

## [2.6.x] - 2026-03-25

Zusammenfassung der Versionen 2.6.0 bis 2.6.99 (2026-03-16 bis 2026-03-25).

### Hinzugefügt
- Permalinks: Der neue `PermalinkService` verwaltet die URL-Struktur von Beiträgen, einschließlich Slug-Erkennung und Migration bestehender Adressen.
- Fehlerberichte: Unter `/admin/error-report` werden Fehlerberichte mit Kontextdaten gespeichert und im Audit-Log vermerkt. Die Übermittlung ist CSRF-geschützt.
- Redaktion: Eigene Verwaltungsseiten für Beitrags-Kategorien, Beitrags-Tags und die Standardwerte der Tabellenanzeige.
- `security.txt` wird unter `/security.txt` und `/.well-known/security.txt` ausgeliefert, mit Kontakt, Canonical, Sprachangabe und Ablaufdatum. Die IndexNow-Schlüsseldatei wird dynamisch erzeugt.
- Kategorien: Beiträge und Seiten nutzen dieselben Kategorien, Seiten haben eine Kategorieauswahl und einen Listenfilter. Die Sammelbearbeitung kann Kategorien setzen oder entfernen.
- Microsoft-365-Standardkategorien wie Copilot, Teams, SharePoint Online, Exchange Online, Intune, Defender und Power Platform stehen automatisch zur Auswahl.
- Kategorien und Tags unterstützen mehrsprachige Archivbasen. Beim Löschen lassen sich verknüpfte Beiträge auf eine Ersatzkategorie bzw. einen Ersatztag umhängen, statt dass der Vorgang abbricht.
- Importer: Das mitgelieferte Plugin `cms-importer` übernimmt WordPress-Inhalte, mit eigener Admin-Oberfläche und Meta-Bericht.
- Mitgliederbereich: Nutzer mit Admin-Rechten sehen im Header einen Einstieg in den Admin-Bereich.

### Geändert
- SEO: Weiterleitungen und erkannte 404-Fehler haben getrennte Admin-Bereiche, Redirects lassen sich wieder direkt anlegen.
- Weiterleitungen gelten jetzt je Site (`site_scope`). 404-Logs speichern den angefragten Host, Dubletten werden nur innerhalb derselben Site verhindert, die Übernahme aus dem 404-Monitor behält die Zuordnung.
- Medienauslieferung: Byte-Range-Anfragen werden unterstützt (`206 Partial Content`, `416`, `Accept-Ranges`, `Content-Range`). Dateien werden blockweise gestreamt, `HEAD` liefert nur die Header.
- Core-Updates werden erst in ein Staging-Verzeichnis entpackt und dann per Verzeichnistausch übernommen. Schlägt die Installation fehl, wird der vorherige Stand aus einer temporären Sicherung wiederhergestellt.
- Debug-Logs liegen standardmäßig nicht mehr im Programmverzeichnis, sondern in einem externen Pfad, der über `LOG_PATH` bzw. `CMS_ERROR_LOG` festgelegt wird.
- HTTPS: Die Weiterleitung auf HTTPS ist Aufgabe von Webserver oder Reverse-Proxy, der mitgelieferte Apache-Fallback erkennt nur noch Proxy-HTTPS. HSTS kommt aus einer gemeinsamen Konfiguration; die Systemdiagnose zeigt, wer für die Weiterleitung zuständig ist.
- Cron: `cron.php` nimmt über das Web nur noch GET und HEAD an, akzeptiert das Cron-Token auch per Header und verhindert parallele Läufe mit einer Sperrdatei. Eine Session wird nicht mehr gestartet.
- Die Themes `cms-phinit` und `365Network` sowie die Plugins `cms-contact`, `cms-feed` und `cms-events` kommen ohne Inline-Skripte und `onclick`-Handler aus. Die Logik liegt in cachebaren Asset-Dateien.
- Theme-Dateien werden in einem eigenen Gültigkeitsbereich gerendert. Variablen eines Templates sind in anderen Templates nicht mehr sichtbar.
- Einstellungen (Allgemein, Performance, SEO, Cookie-Manager, Rechtstexte, Abo) laden beim Speichern alle vorhandenen Schlüssel auf einmal, statt jede Option einzeln abzufragen. Datenbank-Backups lesen Tabellen zeilenweise statt komplett in den Speicher.
- Eingaben werden strenger geprüft: Firewall-Regeln (IP, CIDR, Land, User-Agent) ohne Dubletten, eindeutige Paket-Slugs, Matomo-URL nur als HTTP(S) ohne Zugangsdaten. Zugeordnete Rechtstext-, AGB- und Widerrufsseiten müssen veröffentlicht sein.
- Entwickler: Große Dateien wurden aufgeteilt, die öffentliche API bleibt gleich. Betroffen sind Installer (`InstallerController`, `InstallerService`), globale Helfer (jetzt in `includes/functions/`), die Archivlogik des `ThemeRouter` (`ThemeArchiveRepository`), das Importer-Plugin und die SEO- und Vorschau-Bereiche der Editoren.
- Entwickler: Mail-Einstellungen, Bestellungen, Abo-Einstellungen und das Dokumentationsmodul geben Ergebnisse als Result-Objekte (z. B. `MailSettingsActionResult`, `OrdersActionResult`) und Ansichtsdaten als DTOs zurück statt als lose Arrays.

### Behoben
- `/admin/backups` zeigte eine leere Seite, und Meldungen zu Erstellen, Löschen oder CSRF-Fehlern waren nicht sichtbar. Mail-Backups brachen ab, weil die Dateigröße erst nach dem Löschen der temporären Datei ermittelt wurde.
- `HEAD`-Anfragen auf öffentliche Pfade wie `/feed`, `/forgot-password` oder `/.well-known/security.txt` lieferten 404.
- RSS: Beschreibungen enthielten rohes oder abgeschnittenes Editor.js-JSON. Feeds liefern jetzt lesbaren Text, auch bei unvollständigen JSON-Fragmenten.
- Der Hook `cms_cron_hourly` wurde nie ausgelöst. `cron.php` ruft ihn jetzt höchstens einmal pro Stunde auf, Abrufwarteschlange und Digests von `cms-feed` laufen wieder automatisch.
- Sitzungscookies gingen auf HTTP-Staging-Systemen und bei Cron-Läufen verloren, weil `session.cookie_secure` immer gesetzt war. Das Flag wird nur noch bei erkanntem HTTPS gesetzt.
- Kommentare: Formulare werden für angemeldete Nutzer wieder vorausgefüllt, die Moderation meldet Erfolg korrekt zurück. Die Admin-AJAX-Endpunkte für Beiträge, Seiten, Nutzer und Medien antworten einheitlich.
- SEO: Die Prüfung auf defekte Links nutzt die eingestellte Permalink-Struktur statt fest `/blog/`.
- Sicherheits-Audit: Das Bereinigen des Logs entfernte auch Einträge anderer Kategorien. Gelöscht werden jetzt nur alte Einträge aus Sicherheit und Anmeldung.

### Sicherheit
- Anmeldung: Sitzungen sind zusätzlich an ein signiertes Geräte-Cookie `cms_device` gebunden (höchstens zwei Stunden gültig), auch bei Passkey- und MFA-Anmeldung. Fehlt es oder passt es nicht, endet die Sitzung; Logout löscht beide Cookies. Korrektur mit 4.3.6: Das Geräte-Cookie bindet die Sitzung nicht und schützt nicht vor gestohlenen Sitzungs-Cookies. Fehlt es oder passt es nicht, stellt das CMS es neu aus und die Sitzung läuft weiter; es dient nur dazu, verzögert gestartete Sitzungen angemeldeter Besucher sofort zu starten (AUTH-02).
- Installer: Bestehende Installationen sind per Install-Sperre und Admin-Prüfung gegen öffentlichen Aufruf geschützt. Bei einer Neuinstallation wird das Datenbank-Passwort nicht mehr vorausgefüllt.
- HTTP-Client: Nicht auflösbare Hosts werden blockiert, sofern `allowUnresolvedHosts` nicht ausdrücklich gesetzt ist. Update-Downloads durchlaufen die SSRF- und DNS-Prüfung und werden nur in Core-, Plugin- und Theme-Verzeichnisse installiert.
- Externe Abrufe für Feeds, Editor.js-Linkvorschauen und Importer-Bilder sind auf HTTP(S) ohne eingebettete Zugangsdaten beschränkt. Private Netze werden blockiert, Antwortgröße und Inhaltstyp sind begrenzt.
- Dokumentations-Sync: Nur GitHub-ZIP-Adressen ohne Query, Fragment oder Zugangsdaten sind erlaubt. ZIP-Signatur, Größe und SHA-256 werden geprüft, Einträge vor dem Entpacken auf Pfadtraversal und Steuerzeichen kontrolliert.
- Dokumentations-Sync: Es laufen nur erlaubte Git-Befehle, parallele Läufe verhindert eine Sperrdatei, lokale Änderungen im Dokumentationsverzeichnis blockieren den Sync. Die Anzeige begrenzt Markdown- und CSV-Dateien in der Größe und verwirft Links mit `//`, Backslash oder Steuerzeichen.
- Plugin-Marketplace: ZIP-Pakete werden vor dem Entpacken auf Anzahl der Einträge, entpackte Gesamtgröße und manipulierte Pfade geprüft. Der Theme-Editor bleibt im Theme-Verzeichnis, ignoriert Symlinks und lehnt Binärdaten und zu große Dateien ab.
- Uploads: Der Upload-Endpunkt nimmt nur POST mit genau einer Datei an und prüft Zielpfade segmentweise auf Traversal, versteckte Dateien und Steuerzeichen.
- Mail: Header, Empfänger, Absender und Betreff werden gegen Header-Injection geprüft, `To`, `Subject` und `Return-Path` lassen sich nicht überschreiben. Nicht lokale SMTP-Server und OAuth2-Transporte nutzen immer TLS.
- Admin: Beiträge, Seiten, Medien, Einstellungen, Updates, Kommentare, Hub-Sites, Firewall, AntiSpam, Backups, Dokumentation, Mail, Bestellungen, Pakete und Abo-Einstellungen nehmen nur bekannte POST-Aktionen an. Die Module prüfen Rechte (etwa `comments.view`) und CSRF-Token zusätzlich selbst.
- Admin: Fehlermeldungen enthalten keine Ausnahmetexte mehr, technische Details stehen gekürzt im Log. Audit-Log und Sitzungsliste maskieren IP-Adressen, E-Mail-Adressen sowie Tenant- und Client-IDs.
- Backups: Ziel- und Löschpfade werden per `realpath` gegen das Backup-Verzeichnis geprüft, Symlinks nicht verfolgt. S3-Uploads nehmen nur lesbare Dateien aus dem Backup-Verzeichnis an.
- Kommentare: Öffentliche Kommentarlisten enthalten keine E-Mail-Adressen mehr. Ein Flood-Limit je E-Mail, IP und Nutzer greift, Kommentare zu unveröffentlichten oder geschlossenen Beiträgen werden abgelehnt.
- `/forgot-password` sendet private No-Store-Cache-Header wie Login und Registrierung. Das reCAPTCHA-Secret wird im AntiSpam-Formular nicht mehr vorausgefüllt.

## [2.5.x] - 2026-03-11

Zusammenfassung der Versionen 2.5.0 bis 2.5.30 (2026-03-08 bis 2026-03-11).

### Hinzugefügt
- Mail-Warteschlange: `MailQueueService` versendet E-Mails asynchron über `cron.php`, mit Wiederholungen, Backoff und Verwaltung der Warteschlange.
- Microsoft 365: Token-Abruf für Azure-Mail mit Cache, Zugriff auf Microsoft Graph und ein Mail-Log für nachvollziehbaren Versand.
- LDAP: Anmeldung über LDAP mit Statusansicht im Admin und erstem Abgleich der LDAP-Konten mit lokalen Benutzern.
- API: Neue Routen für Seiten und Medien. Die Benutzerliste im Admin hat eine Rasteransicht.
- SEO: Die Bibliothek `melbahja/seo` ist eingebunden. Schema.org-Daten entstehen über deren Klassen statt über handgebaute JSON-LD-Strings.
- Sitemaps: `pages.xml`, `posts.xml`, `images.xml`, `news.xml` und der Index `sitemap.xml` werden getrennt erzeugt. URLs lassen sich im Admin manuell an IndexNow und Google melden.
- Diagnose: `/admin/diagnose` zeigt Autoloader, Produktivpakete, Asset-Bundles und Plattformwarnungen der Vendor-Registry.
- Diagnose: Bootstrap-Profil je Modus (CLI, API, Admin, Web) mit Kaltstartzeit bis `bootstrap.ready` und den teuersten Phasen, auch ohne `CMS_DEBUG`. Die Messung beginnt vor dem Laden der Abhängigkeiten.
- Private Dateien von Mitgliedern werden über `GET /media-file` mit Rollen- und Besitzerprüfung, passender Cache-Regel und `Last-Modified` ausgeliefert.
- Statistik: Die Nutzung von Admin- und Mitgliederfunktionen wird datensparsam erfasst und in der SEO-Analyse angezeigt. Die Diagnose zeigt Abfragezähler, langsame SQL-Abfragen und Laufzeitmarken.

### Geändert
- Datenbankschema v17: Die Tabellen `passkey_credentials`, `cms_favorites` (v16) und `cms_security_log` (v17) gehören zum regulären Schema und werden bei Updates angelegt.
- Cache-Header sind auf Proxys ausgelegt (`s-maxage`, `stale-if-error`, `Surrogate-Control`), mehrere `Vary`-Angaben werden zusammengeführt. OPcache wird mit den 30 größten PHP-Dateien vorgewärmt, Core Web Vitals kommen aus echten Felddaten.
- Uploads werden weiter als Anhang mit `nosniff` ausgeliefert, sichere Bildformate aber wieder inline. Medienbibliothek, Editor.js und Beitragsbilder nutzen dafür eigene Vorschau-URLs.
- Admin: Seiten-, Beitrags- und Hub-Editor enthalten keine großen Inline-Skripte mehr. Performance-, Mitglieder- und System-Unterseiten teilen sich Seitengerüst und Unternavigation.
- Standard-Theme: `home.php` lädt nur noch Daten und bindet die Partials `home-landing.php` und `home-blog.php` ein. Änderungen an Landing- oder Blog-Startseite betreffen jeweils nur eine Datei.
- Entwickler: Große Dienste wurden in kleinere Klassen aufgeteilt, darunter `SiteTableService`, `SeoMetaService`, `LandingSectionService`, `EditorJsMediaService` und `DocumentationSyncService`. Die bisherigen Klassen bleiben als Einstiegspunkt bestehen.
- Datei-, Temp- und Bildfehler in Feeds, Dateimanager, Bildverarbeitung, Sitemaps, Font-Manager und Performance-Modul werden ausgewertet statt mit `@` unterdrückt.
- Marketplace: Pakete ohne Prüfsumme sind als „Nur manuell“ gekennzeichnet.
- Admin: Hinweise, leere Tabellen und Moderationslisten verhalten sich einheitlich.

### Entfernt
- `media-proxy.php`: `GET /media-proxy.php` leitet auf `/member/media` weiter, Uploads per POST übernimmt der Upload-Dienst. Die Sonderregel in `.htaccess` entfällt.
- Die ungenutzten Bibliotheken `schema-org/` und `tabler/libs/` sowie veraltete Autoloader-Einträge (`image/`, `rate-limiter/`).

### Behoben
- Sitemaps: Die Erzeugung auf Webservern brach wegen eines nicht definierten `STDOUT` ab.
- SEO: „Sitemaps generieren“ und „robots.txt schreiben“ meldeten „Sicherheitstoken ungültig.“
- Passkeys: Eine fehlende Migration führte zu einem Fatal Error auf der Sicherheitsseite im Mitgliederbereich.
- CSRF: Seiten mit mehreren Formularen für dieselbe Aktion lehnten gültige Anfragen ab. Login- und Passkey-Protokollierung riefen `cms_log()` mit falscher Signatur auf.
- Kommentare: `POST /comments/post` war nicht registriert. Frontend-Kommentare landen wieder in der Moderation, die Einzelfreigabe setzt den Status `approved`.
- Mitglieder: Persönliche Upload-Verzeichnisse werden bei Bedarf angelegt. Seitenbild-Uploads scheiterten an einem falschen Methodenaufruf.
- Admin: Speichern des Inhaltsverzeichnisses (`HY093`), Gruppenverwaltung, Benutzeranlage und die fehlende Tabelle `site_tables` sind behoben. Redirect-Manager, Mail-Einstellungen, Updates und Dokumentation zeigten leere Seiten.

### Sicherheit
- Marketplace: Automatische Installation nur mit Paket-URL, erlaubtem Host und gültiger SHA-256-Prüfsumme. Der Download wird vor dem Entpacken gegen die Prüfsumme geprüft.
- Downloads für Updates, Marketplace und Dokumentation sind auf feste Hosts beschränkt (`365network.de`, GitHub, GitHubusercontent, Codeload).
- ZIP-Pakete aus Marketplace und Updates werden vor dem Entpacken auf `../` und absolute Pfade geprüft.
- `config.php`, `install.php` und `cron.php` senden private No-Store-Cache-Header.

## [2.4.x] - 2026-03-08

Zusammenfassung der Versionen 2.4.0 bis 2.4.1 (2026-03-08).

### Hinzugefügt
- LDAP: Externe Verzeichnisdienste lassen sich für die Anmeldung anbinden, ein erster Abgleich der Benutzerkonten ist vorbereitet.
- Admin: Neue Einstellungsseiten bündeln Status und Konfiguration für Login, Anmeldeanbieter und LDAP.
- Die Dienste `SettingsService`, `GraphApiService`, `AzureMailTokenProvider` und `MailLogService` bilden die Grundlage für Mail- und Microsoft-365-Anbindungen.

### Geändert
- Mail: `MailService` verschickt über die mitgelieferten Komponenten Symfony Mailer und Symfony Mime, mit verbesserter Fehlerbehandlung.
- SEO: Medienscans schließen bestimmte Pfade aus und ermitteln Verzeichnisgrößen zuverlässiger.
- Admin: Benutzerlisten, Medien- und API-nahe Verwaltungsseiten wurden aufgeräumt.

## [2.3.x] - 2026-03-07

Zusammenfassung der Versionen 2.3.0 bis 2.3.1 (2026-03-07).

### Hinzugefügt
- SEO-Suite mit eigenen Unterseiten für Audit, Meta-Daten, Social Media, Schema, Sitemap und technisches SEO.
- Editor: Unter dem Seiten- und Beitragseditor stehen Karten für SEO, Lesbarkeit und Vorschau mit Live-Bewertung, Social-Vorschau und erweiterten SEO-Feldern.
- Sitemaps für Inhalte, Bilder und News lassen sich neu erzeugen und überwachen.
- Performance: Bilder in `uploads/` lassen sich gesammelt in WebP umwandeln. Verweise in Medien, Seiten, Beiträgen und SEO-Daten werden auf die neue Datei umgestellt.

### Geändert
- Aktionen in Firewall, AntiSpam, Plugins, Fonts, Performance und Sicherheits-Audit werden strukturiert im `audit_log` protokolliert.

### Behoben
- Font-Manager: Der Download von Google Fonts nutzt Ausweichwege für `css` und `css2` und kommt mit typischen SSL- und CA-Problemen auf Shared Hosting und Windows besser zurecht.
- SEO-Audit: Fehlende Bewertungs- oder Problemdaten führten zu Notices und Warnings.

## [2.2.0] - 2026-03-07

### Hinzugefügt
- Performance ist ein eigener Hauptbereich mit Unterseiten für Cache, Medien, Datenbank, Einstellungen und Sessions.
- System: Antwortzeit, Cron-Status, Speicherbelegung, geplante Aufgaben, Health-Check und E-Mail-Alarme ergänzen Info, Diagnose und Monitoring.

### Geändert
- Die Admin-Navigation trennt SEO, Performance, System, Info und Diagnose in eigene Hauptmenüs.

## [2.1.x] - 2026-03-07

Zusammenfassung der Versionen 2.1.0 bis 2.1.2 (2026-03-07).

### Hinzugefügt
- System-Info und Diagnose können fehlende Tabellen anlegen und Tabellen reparieren. Die Diagnose prüft das Core-Schema mit 30 Tabellen, darunter `posts`, `comments`, `messages`, `audit_log` und `custom_fonts`.
- Schriften: Google Fonts lassen sich DSGVO-konform lokal speichern und im Frontend einbinden. Neue Tabelle `custom_fonts`, Schema-Version v9.
- Rollen und Rechte: Unter „Benutzer & Gruppen“ lassen sich neue Rollen und Rechte anlegen, die Matrix arbeitet mit dynamischen Rollen.
- Medien: Der Ordner `member` ist ein geschützter Systembereich, der vor dem Öffnen eine Bestätigung verlangt. Bilder daraus erscheinen nicht in der Auswahl für Vorschaubilder.
- Rechtstexte: Profiltyp „Firma“ oder „Privat“ mit passenden Pflichtfeldern.
- Rechtstexte: Beim Anlegen oder Zuordnen von Datenschutz-, AGB- und Widerrufsseiten werden `cookie_policy_url` im Cookie-Manager und die Seiten-IDs für Abo und Checkout automatisch gesetzt.

### Geändert
- Medienbibliothek: Standardmäßig Listenansicht, mit Suche, Kategoriefilter und Löschen von Dateien und Ordnern. Die doppelte Tab-Navigation ist entfallen.
- Admin: Theme-Seiten, Dashboard, Beiträge und Benutzer nutzen Tabler Icons.

### Behoben
- Rechte: `Auth::hasCapability()` berücksichtigt gespeicherte Rechte aus `role_permissions`, neu angelegte Rollen wirken sofort. Rollenauswahl und Filter der Benutzerverwaltung nutzen dieselbe Rollenquelle.
- Medien: Vorschaupfade für Dateinamen mit Leerzeichen oder Umlauten werden korrekt kodiert, Weiterleitungen nach Aktionen funktionieren wieder.
- Löschen einzelner Seiten und Beiträge funktionierte nicht zuverlässig und meldete Fehler nicht.
- CSRF-Token wurden auf normalen GET-Aufrufen nicht erzeugt, die Token-Reihenfolge in Admin-Formularen war fehlerhaft.
- Diagnose und System-Info lösten TypeErrors aus.
- Firewall und AntiSpam: Kennzahlen, Formulare und Listen wurden außerhalb des Admin-Containers dargestellt.

## [2.0.x] - 2026-03-07

Zusammenfassung der Versionen 2.0.0 bis 2.0.9 (2026-02-28 bis 2026-03-07).

### Hinzugefügt
- Nachrichten zwischen Mitgliedern mit Posteingang, Gesendet-Ansicht, Unterhaltungen, Empfängervorschlägen und Soft-Delete. Neue Tabelle `cms_messages` (Schema v8) und `MessageService`.
- Editor.js steht neben SunEditor für blockbasierte Inhalte zur Verfügung.
- Neue Dienste für Kommentare, Cookie-Einwilligung, Datei-Uploads, PDF-Erzeugung, Site-Tables und Übersetzungen.
- Routing: Der Mitgliederbereich liegt unter `/member/dashboard`. Themes können ein eigenes Dashboard und eigene Seitenvorlagen mitbringen, Formulare im Mitgliederbereich und auf der Kontaktseite haben eigene POST-Routen.
- Impressum-Generator: Abschnitte zu Haftung für Inhalte, Haftung für Links und Urheberrecht sowie Felder für Website-Name, Registergericht, verbundene Domains und Datenschutzbeauftragten.
- SEO: `SEOService` stellt Startseitentitel, Startseitenbeschreibung, Meta-Beschreibung, Titelformat und Trennzeichen für Themes bereit.
- Theme-Editor: Zugriff lässt sich mehreren Rollen erlauben (`theme_editor_roles`).
- Abos: Neuer Tab „Übersicht“ mit Statistik, Benutzer-Abos und Gruppenzuordnung.
- Verwaltung für Rollen und Berechtigungen sowie Brand-Schriften im Font-Workflow.

### Geändert
- **Achtung:** PHP 8.2 ist ab 2.0.0 Mindestvoraussetzung.
- Updates: Die GitHub-Quelle ist über `update_github_repo` und `update_github_api` einstellbar.
- Rollen werden in Benutzern, Gruppen, Theme-Einstellungen und Einstellungen aus `cms_roles` gelesen statt aus festen Listen.
- Admin: Dashboard, Beiträge, Benutzer und Theme-Seiten wurden neu aufgebaut. Bestätigungen laufen über einen eigenen Dialog statt `window.confirm()`.

### Entfernt
- Marketplace-Bereich in den Theme-Einstellungen und die fest eingetragene Karte „Aktive Module“ in den Einstellungen.

### Behoben
- Rechtstexte wurden in der Beitragstabelle statt als Seiten gespeichert.
- Medien: CSRF-Fehler beim Navigieren in Ordnern. Das Token wird nach jeder Prüfung erneuert, fehlgeschlagene Anfragen werden mit neuem Token wiederholt.
- Abos: SQL-Fehler beim Speichern der Einstellungen, bei der Planzuweisung an Gruppen und beim Löschen von Plänen. Aktive Benutzer-Abos fehlten im Tab „Zuweisungen“.
- System: Die Anzeige der CMS-Tabellen ging fest von 22 Tabellen aus.
- Ungültige Einträge in Menü- und Theme-Arrays führten zu Fehlern und werden jetzt übersprungen.
- Der Installer des JPG-Plugins nutzte falsche Spaltennamen der Tabelle `cms_settings`.

### Sicherheit
- Sicherheitsprüfung mit 10 kritischen und 9 hoch eingestuften Korrekturen, unter anderem zu XSS, CSRF, Pfadtraversal, Admin-Passwort und SQL-Injection.

## [1.9.x] - 2026-02-28

Zusammenfassung der Versionen 1.9.0 bis 1.9.5 (2026-02-27 bis 2026-02-28).

### Hinzugefügt
- Mitgliederbereich: Die Seitenleiste hat ausklappbare Plugin-Bereiche.
- Updates: Core-Updates lassen sich per Schaltfläche starten.

### Geändert
- Die Plugin-Verwaltung hat ein neues, responsives Layout.
- Medien und Seiten nutzen zum Löschen einen eigenen Dialog statt `window.confirm()`.

### Entfernt
- Ungenutzte Widgets im Widget-Dashboard.

### Behoben
- ThemeCustomizer speicherte NULL-Werte falsch.
- Fehlerhafte Ausgabepufferung im Plugin-Admin.
- Benutzerverwaltung: Doppeltes HTML entfernt, Spalte „Letzter Login“ und Löschen-Schaltfläche ergänzt.

### Sicherheit
- Medien: Dateinamen und Alt-Texte werden gegen XSS escaped. Seiteninhalte werden mit `wp_kses_post` bereinigt.
- Backups: Schutz gegen Pfadtraversal bei Dateinamen. Die Benutzerverwaltung ist gegen direkten Aufruf gesperrt.

## [1.8.x] - 2026-02-26

Zusammenfassung der Versionen 1.8.0 bis 1.8.5 (2026-02-22 bis 2026-02-26).

### Hinzugefügt
- Firewall mit IP-Sperren, Geo-Filter und Anfrageanalyse. AntiSpam und Sicherheits-Audit wurden neu aufgebaut.
- Theme 365Network: Customizer für Farben, Typografie, Layout, Header, Footer und Buttons.
- Mitgliederbereich: Plugin-Navigation mit Unterpunkten.

### Entfernt
- Theme TechNexus.

### Behoben
- Neue Seiten wurden als Entwurf angelegt und lieferten öffentlich 404. Der Standardstatus ist jetzt „veröffentlicht“.
- `Security::escape()` akzeptiert auch Ganzzahlen. Der WYSIWYG-Editor kodierte Inhalte doppelt.
- GitHub-Daten werden per cURL statt `file_get_contents` geladen.

## [1.7.x] - 2026-02-22

Zusammenfassung der Versionen 1.7.0 bis 1.7.9 (2026-02-22).

### Hinzugefügt
- Rollen und Rechte mit feingranularen Capabilities.
- Support-Tickets mit Prioritäten und Status im Admin.
- Theme-Marketplace mit 10 Themes und Vorschau, Plugin-Marketplace mit Kategorien und Suche.
- Font-Manager für lokale Schriften mit Upload und Theme-Einbindung.
- Update-Manager für Core, Plugins und Themes über die GitHub-API.
- Site-Tables mit Import und Export als CSV und JSON.
- Admin-Verwaltung für das Mitglieder-Dashboard mit Übersichts- und Statusseite.

### Geändert
- Der Theme-Customizer bietet über 50 Optionen in 8 Kategorien.

## [1.6.x] - 2026-02-22

Zusammenfassung der Versionen 1.6.0 bis 1.6.9 (2026-02-21 bis 2026-02-22).

### Hinzugefügt
- Cache leeren und Assets neu erzeugen.
- AntiSpam-Einstellungen und Generator für Rechtstexte.
- Cookie-Richtlinie im Rechtstexte-Generator, mit Anzeige des aktuellen Zustimmungsstatus.
- Site-Tables mit Anlegen, Bearbeiten, Löschen sowie Import und Export.
- Cookie-Verwaltung mit Dienstbibliothek und Prüfungen.

### Geändert
- Die Erzeugung der Rechtstexte wurde vereinfacht, der Menüpunkt umbenannt.

## [1.5.x] - 2026-02-21

Zusammenfassung der Versionen 1.5.0 bis 1.5.9 (2026-02-21).

### Hinzugefügt
- DSGVO-konforme Datenlöschung und Seite für das Sicherheits-Audit.

### Geändert
- Support: Die Dokumentation wird über die GitHub-API geladen und serverseitig gerendert. Je Bereich gibt es eine Übersichtsseite, die Dokumentliste wird 5 Minuten zwischengespeichert und lässt sich neu laden.
- Support: Zeitlimits für GitHub-Abrufe auf 4 bzw. 6 Sekunden gesenkt.

### Behoben
- Tabellenname `usermeta` in `user_meta` korrigiert.
- Der Einstellungsname für eigenen robots.txt-Inhalt war falsch.

## [1.4.x] - 2026-02-21

Zusammenfassung der Versionen 1.4.0 bis 1.4.9 (2026-02-21).

### Hinzugefügt
- Versionsanzeige im Kopf des Admin-Dashboards.
- Seiten für Plugin- und Theme-Marketplace mit eigenen Einstellungen.
- Erweiterte Verwaltung der Landing-Page.
- Dokumentation wird rekursiv aus Unterverzeichnissen geladen und in der Seitenleiste gruppiert.

### Geändert
- Abos: Der Paket-Editor ist in die Übersicht integriert, Einstellungen haben eine eigene Seite. Navigation und Beschriftungen wurden überarbeitet.
- Die Bestellverwaltung nutzt dasselbe Design wie „Benutzer & Gruppen“.
- Logs werden nur noch bei `CMS_DEBUG=true` geschrieben.

## [1.3.x] - 2026-02-20

Zusammenfassung der Versionen 1.3.0 bis 1.3.6 (2026-02-20). Mit 1.3.0 wurde 365CMS erstmals öffentlich veröffentlicht.

### Hinzugefügt
- Abos und Checkout.
- Blog mit Beitragsliste und Einzelansicht.
- Seitenverwaltung mit Erfolgs- und Fehlermeldungen.

### Geändert
- Datenbankschema v3 mit Tabellen für Blogbeiträge.

### Sicherheit
- CSRF-Token in den Formularen der Benutzer- und Beitragsverwaltung werden korrekt verarbeitet.

## [1.2.x] - 2026-02-20

Zusammenfassung der Versionen 1.2.0 bis 1.2.7 (2026-02-18 bis 2026-02-20).

### Hinzugefügt
- Medien: Media-Proxy und AJAX-Verarbeitung für Medienaktionen mit Authentifizierung.
- Mitgliederbereich: Favoriten und Nachrichten, überarbeitetes Menü.
- Abos: Zahlungsart lässt sich ändern.

### Geändert
- Fehlerbehandlung und Ablage von Medien-Uploads überarbeitet.

### Behoben
- Ermittlung der AJAX-URL schlug in manchen Umgebungen fehl.

## [1.1.x] - 2026-02-18

Zusammenfassung der Versionen 1.1.0 bis 1.1.9 (2026-02-10 bis 2026-02-18).

### Hinzugefügt
- Admin: Verwaltung von Landing-Page und Themes. Die Landing-Page hat eine eigene Footer-Verwaltung.
- Cookie-Scan mit serverseitigen Prüfungen und Heuristik über die Inhalte.
- Experten: Statuswechsel, Skill-Vorlagen und Plugin-Einstellungen. Die Event-Verwaltung wurde erweitert.
- Mitglieder: `MemberService` und Medienverwaltung mit Upload.
- Dashboard: Logo-Upload, die Zahl der Widgets steigt auf vier.

## [1.0.x] - 2026-02-09

Zusammenfassung der Versionen 1.0.0 bis 1.0.9 (2026-02-01 bis 2026-02-09).

### Geändert
- Admin: Zwölf Bereiche trennen Dienst, AJAX-Endpunkt und Ansicht.
- Dienste nutzen das Tabellenpräfix der Datenbank statt fest eingetragener Tabellennamen.
- `createTables()` in Datenbank und `SubscriptionManager` läuft nur noch, wenn nötig.

### Behoben
- Fehlerhafte Präfix-Interpolation in SQL-Abfragen des Dashboards.
- Abos: Fehlendes `?>` im Dialog „Plan anlegen“; Preise werden vor `number_format()` als Zahl behandelt.
- Fehler in den Präfix-Methoden der Datenbank und beim Abmelden.

### Sicherheit
- Sicherheitskorrekturen in mehreren Core-Klassen.

## [0.x] - 2026-01-01

Sammelabschnitt der Vorversionen 0.5.0 bis 0.9.9 aus dem Januar 2026. Mit 0.5.0 begann 365CMS v2 als Neuentwicklung und Migration von 365CMS v1; die Versionen 0.1 bis 0.4 von v1 (2024 bis 2025) waren eine interne Entwicklungsphase und nicht öffentlich. Die erste stabile Linie beginnt mit 1.0.0.

### Hinzugefügt
- Core mit Hooks, Datenbank, Authentifizierung, Routing über `index.php`, Installer und Updater.
- Admin-Bereich mit Benutzerverwaltung, Systemstatus, Plugin-Manager mit Unterverzeichnissen, Theme-Erkennung, Cache leeren und einem Dashboard auf AJAX-Basis; gegen Ende von 0.9 neu gestaltet.
- Mitgliederbereich mit Profil, Sicherheit, Abo und Datenschutz sowie eine Abo-Verwaltung mit Plänen.
- MFA, OAuth und Social Login, Angriffserkennung und erste DSGVO-Funktionen.
- E-Mail-System mit Vorlagen und Warteschlange, Job-Warteschlange mit Zeitplanung, Backups mit eigener Verwaltungsseite.
- Buchungen mit Konflikterkennung, Pufferzeiten und Urlaubssperren, LiteSpeed-Cache-Anbindung, PWA-Unterstützung und eine Grundlage für Mandantenfähigkeit.

### Geändert
- Modularer Aufbau: `index.php` schrumpfte von 258 auf 72 Zeilen, das Session-Management liegt im Autoloader.

### Behoben
- Zahlreiche Anfangsfehler in Routing, Pfaden zu CSS und JS, Tabellenpräfixen und Datenbankschema, Namespaces sowie in der Plugin- und Abo-Verwaltung.

### Sicherheit
- Mehrere kritische Probleme geschlossen, darunter SQL-Injection, offengelegte Zugangsdaten, XSS im Mitgliederbereich, unsichere CORS-Konfiguration und fehlende Rechteprüfungen in Gruppen-, Abo- und Theme-Editor-Verwaltung.
