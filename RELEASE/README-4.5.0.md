# 365CMS – Release-Pakete 4.5.0

Stand 31.12.2026, Datenbankschema `v31`, PHP ab 8.4.1, MySQL ab 5.7 oder MariaDB, Theme `cms-default` 1.3.3. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update

1. Backup anlegen und `php cli.php check` als Benutzer des Webservers ausführen.
2. Unter *Admin → Updates* installieren oder die Dateien durch das Update-Paket ersetzen.
3. *Updates → Datenbank* oder `php cli.php schema:update --backup` ausführen (Schema `v31`).
4. Nur beim Update von 4.3.x: *Medien-Werkzeuge → Verwendungsindex neu aufbauen* einmal ausführen.

## Hinweise zu 4.5.0

- Schema v31 ergänzt nur: Tabelle `content_drafts`, Spalte `source` an den Versionen, Spalten `draft` und `locale` an den Vorschau-Links. Auf Websites mit mehr als 5.000 Versionen entstehen die Spalten erst im Datenbank-Update.
- Freigabepflicht: Nach dem Update ist sie aus. Einschalten unter *Einstellungen → Inhalte* mit „Änderungen an veröffentlichten Inhalten brauchen eine Freigabe“.
- „Aktualisieren“ wirkt weiter sofort. Automatisches Speichern schreibt bei veröffentlichten Inhalten jetzt in die Arbeitsfassung.
- Zurück auf 4.4.6: Die alte Version läuft mit dem neuen Schema, zeigt aber keine Arbeitsfassungen. Offene vorher veröffentlichen oder verwerfen.
- Eigene Plugins und Themes: Die Diagnose nennt Dateien, die englische Texte direkt aus Spalten wie `title_en` lesen. Sie laufen weiter, die Spalten entfallen mit 5.0.
- `robots.txt`: Eine eigene Fassung bleibt unverändert. Steht dort `Disallow: /cache/`, zusätzlich `Allow: /cache/optimized-assets/` eintragen, damit Suchmaschinen die Seiten mit Gestaltung sehen.
- Offene Editoren vor dem Update speichern und danach neu laden.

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

## Geändert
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

## Behoben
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

## Sicherheit
- Editoren für Beiträge, Seiten, Wissensdatenbank und Einträge: Werte eigener Felder, die nur eine andere Rolle bearbeiten darf, lassen sich nicht mehr aus dem Formular erschließen.
- Der Versionsvergleich von Beiträgen und Seiten zeigt solche Werte nicht mehr, auch nicht bei abgeschalteten oder gelöschten Feldern. Er meldet nur, dass sich weitere Felder geändert haben.
- Datenschutz: Datenauskunft und Kontolöschung berücksichtigen Downloads und Download-Versionen (angelegt, geändert, in den Papierkorb gelegt).
- Akkordeons werden beim Speichern bereinigt wie andere Blöcke. Das Mitgliederprofil entfernt daraus auch Plugin-Blöcke in älterer Schreibweise.
- Der Nutzungsindex der Blockvorlagen kennt Akkordeons und ältere Schreibweisen. Er wird nach dem Update einmal neu aufgebaut.

Alle Änderungen aus 4.4.x stehen im Changelog.
