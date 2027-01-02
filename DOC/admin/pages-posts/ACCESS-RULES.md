# Zugriffsregeln

Kurzbeschreibung: festlegen, wer Beiträge, Seiten und eigene Einträge lesen darf (seit 4.6.1).

**English summary:** An access rule names who may read content: everyone signed in, roles, groups or plans. Meeting one condition is enough. Rules are managed at `/admin/access-rules` with the capability `content_access.manage` and assigned in the editors, in bulk from the lists, or as a default for a category or content type. Before a change makes content readable for more people, the page names the number of items and asks for confirmation. Since 4.6.2 content with a rule can open on a certain day of the membership and close again after a number of days.

## Zugang

Adresse `/admin/access-rules`, im Menü *Bausteine → Zugriffsregeln* (Menü „Strukturiert“: *Personen*). Die Seite braucht das Recht `content_access.manage`, keine Adminrolle. Ohne Regel sind alle veröffentlichten Inhalte öffentlich.

## Regel anlegen

Die Vorlagen „Angemeldete“, „Ein Paket“ und „Eine Gruppe“ füllen das Formular. Eine Regel hat einen Namen, mindestens eine Bedingung, einen Hinweis auf Deutsch und Englisch, ein Ziel für den Knopf und die Angabe, ob Suchmaschinen den Teaser aufnehmen dürfen. Die Liste nennt die Wirkung in einem Satz und die Stellen, die die Regel verwenden.

Administratoren lesen immer alles, Autoren ihre eigenen Inhalte und die Redaktion alles, was sie in der Verwaltung ansehen darf. Bedingungen zu gelöschten Gruppen oder Paketen nennt das Formular; beim Speichern entfallen sie.

## Ändern und löschen

Werden Inhalte für mehr Personen lesbar, zeigt die Seite vor dem Speichern ihre Zahl. Gezählt werden veröffentlichte, geplante und private Inhalte. Ändert sich die Zahl bis zur Bestätigung, fragt die Seite noch einmal. Blöcke mit der Regel nennt sie getrennt.

Eine verwendete Regel braucht beim Löschen eine Ersatzregel. Steht sie an einem Block, ändere zuerst den Block.

## Vorgaben

Ein Inhalt ohne eigene Angabe erbt von der Hauptkategorie und ihren Eltern, dann vom Inhaltstyp. Weitere Kategorien zählen nicht. Die Vorgaben stehen unter der Liste der Regeln, mit der Zahl der Inhalte, die sie erben. Kategorienliste und Inhaltstyp verweisen dorthin.

Auch wer eine Kategorie verschiebt oder löscht, sieht vorher, wie viele Inhalte dadurch offener werden. Nach dem Löschen wechseln Beiträge und Seiten in die Ersatzkategorie. Seiten ohne Ersatzkategorie erben nur noch vom Inhaltstyp.

## Karte „Zugriff“ im Editor

Die Karte steht unter dem Status und nennt zugeklappt die geltende Regel und ihre Herkunft. Aufgeklappt zeigt sie, wer lesen darf, was Gäste sehen, und den Teaser. Die Wahl gilt ab dem Speichern, auch wenn die übrigen Änderungen in die Arbeitsfassung kommen. Rechtstexte, Seiten der Anmeldung und die Kontaktseite bleiben öffentlich.

| Änderung | Nötiges Recht |
|---|---|
| strenger | Inhalt bearbeiten |
| für mehr Personen lesbar | Inhalt veröffentlichen |
| für mehr Personen lesbar, mit Freigabestufen | `content_access.manage` |

Dasselbe gilt für den Wechsel der Hauptkategorie, in Listen, Arbeitsfassungen, Release-Paketen und beim Import, und auch für Entwürfe.

Die Regel gilt für alle Sprachen. Darf eine Rolle nach ihren Bereichsregeln nur andere Sprachen als Deutsch bearbeiten, ändert sie die Regel nicht, auch nicht strenger.

## Zeitangabe (seit 4.6.2)

Unter der Regel stehen zwei Felder:

| Feld | Bedeutung | leer |
|---|---|---|
| Frei ab Tag | der wievielte Tag der Mitgliedschaft | sofort |
| Frei für (Tage) | so lange bleibt der Inhalt offen | ohne Ende |

Gezählt wird ab dem Beginn des Pakets, dem Beitritt zur Gruppe oder der Registrierung, in Kalendertagen ab 0:00 Uhr. Tag 0 ist der Tag des Beginns. Für „Mitglied seit“ rechnet die Karte dir das Datum aus.

Für einen Kurs brauchst du nur eine Regel: Gib jeder Lektion einen anderen Tag, auch über die Sammelaktion.

- Wer warten muss, liest „Für dich ab {Datum}“ statt eines Angebots zum Kauf. Nach Ablauf nennt der Hinweis den letzten freien Tag.
- Wer über mehrere Pakete oder Gruppen Zugang hat, liest ab der frühesten Freigabe. Eine Rolle öffnet sofort.
- Eine neue Zeitangabe gilt ab dem Speichern für alle Mitglieder, auch für bestehende. Ein Inhalt, den sie schon lesen, kann dadurch zugehen.
- Früher, länger oder ohne Zeitangabe zählt als Öffnen und braucht das Recht aus der Tabelle oben.
- In Feed, Suche für Gäste, öffentlicher API und Newsletter steht nur der Teaser, wie bei jeder Regel.
- Downloads folgen ihren eigenen Stufen, nicht der Zeitangabe. Vorschau-Links zeigen den Inhalt sofort.

Mitglieder finden ihre Inhalte unter *Deine Inhalte*: „Jetzt frei“ und „Demnächst“ mit Datum. Den Menüpunkt gibt es, sobald es eine Zugriffsregel gibt. Inhalte mit dem Status „Privat“ stehen dort nicht.

## Regel an einem Block

Öffne im Block-Editor das Blockmenü (**Strg + /**) und wähle „Sichtbar für“. „Nur für“ zeigt den Block den Personen, auf die die Regel passt, „Nicht für“ allen anderen. Das Schloss über dem Block nennt die Regel; ein Klick darauf ändert sie. An Akkordeon und Spalten gilt die Regel auch für die Blöcke darin.

- Ein wiederverwendbarer Block kann selbst eine Regel tragen. Innen gelten dann beide, seine und die der Vorlage.
- Am veröffentlichten Inhalt nimmt eine Blockregel nur zurück, wer den Inhalt lockern darf. In der Arbeitsfassung geht es, geprüft wird beim Veröffentlichen.
- Stellst du eine Version mit weniger Blockregeln wieder her, sagt es die Meldung.
- „Text prüfen“ in der Karte „Barrierefreiheit“ nennt Übersetzungen mit anderen Blockregeln und Dateien im gesperrten Text, die trotzdem öffentlich sind. Vertrauliche Dateien gehören in einen Download mit Zugriffsstufe.
- SunEditor und HTML-Feld kennen keine Blockregeln.

## Listen

Sobald es eine Regel gibt, nennt das Statusfeld den Zugriff („Zugriff: Nur Premium, ab Tag 7“). Dazu kommen der Filter „Zugriff“ und die Sammelaktion „Zugriff setzen“ für Regel und Zeitangabe. Beide lassen sich einzeln ändern. Was du nicht öffnen darfst, bleibt unverändert und steht als Zahl in der Meldung.

## Vorschau als Gast oder mit Zugang

Gibt es eine Zugriffsregel, hat die Live-Vorschau eine zweite Auswahl. Ein eigenes Konto zum Ausprobieren brauchst du nicht.

| Ansicht | Zeigt |
|---|---|
| Redaktion | den ganzen Text mit allen Blöcken |
| Gast | die veröffentlichte Fassung ohne Anmeldung: bei gesperrtem Inhalt Teaser, Hinweis und Knöpfe |
| Person mit Zugang | den Text für jemanden, der alle Regeln erfüllt; Blöcke mit „Nicht für“ fehlen |

Die Live-Vorschau beachtet Regel und Zeitangabe aus der Karte „Zugriff“, auch vor dem Speichern. Gespeicherte Vorschau und Vorschau-Link bieten dieselbe Auswahl über dem Text. Wer einen Vorschau-Link hat, kann den ganzen Text lesen, auch ohne Zugang.

## Export und Import

Pakete aus *Import/Export* enthalten Regeln, Zuordnungen, Zeitangaben und Vorgaben an Kategorien und Inhaltstypen. Regeln exportiert und importiert nur, wer `content_access.manage` hat. Beim Import zählt der Name der Regel.

- Fehlt die Regel auf dieser Website, kommt der Inhalt als Entwurf an. Das Ergebnis nennt ihn und die Regel.
- Blöcke mit einer unbekannten Regel bleiben verborgen, bis du sie neu zuordnest.
- Eine Gruppe oder ein Paket, das es hier nicht gibt, entfällt aus der Regel. Bleibt keine Bedingung übrig, lege die Regel von Hand an.
- Das Überschreiben einer verwendeten Regel lehnt der Import ab, wenn sie danach mehr Personen zuließe. Ändere sie dann auf der Seite der Zugriffsregeln.
- Vorgaben für Beiträge und Seiten insgesamt stehen nicht im Paket. Inhalte, die auf der Quelle darüber gesperrt waren, bekommen die Regel direkt.

## Themes und Plugins

Themes und Plugins können Inhalte selbst aus der Datenbank lesen und dabei die Regeln übergehen. Solche Stellen nennt der Abschnitt „Erweiterungen mit eigenem Zugriff“ unter der Liste der Regeln. Öffne die betroffene Seite als Gast und gib die Fundstelle an den Hersteller weiter. Die Prüfung sieht nur Seiten, die jemand aufruft. Direkte Abfragen über PDO und Kopien in eigenen Tabellen oder Dateien erkennt sie nicht. Sieh deshalb nach der ersten Regel Startseite, Archive und Suche selbst als Gast an.

## Was eine Regel nicht schützt

- **Dateien:** Bilder und Dokumente im Medienordner bleiben über ihre Adresse abrufbar. Vertrauliche Dateien gehören in einen Download mit Zugriffsstufe.
- **Titel, Auszug und Beitragsbild:** Sie bleiben als Teaser öffentlich, auch in Feed, Suche und Newsletter. Soll niemand den Inhalt bemerken, setze den Status „Privat“ und dazu die Regel.
- **Beschreibung für Suchmaschinen und freigegebene Felder:** Was du dort einträgst, lesen alle.
- **Früher Veröffentlichtes:** Suchmaschinen, Feed-Leser und Archive behalten einen Text, der einmal öffentlich war.
- **Schon geladene Seiten:** Gästen zeigt der Browser eine Seite bis zu fünf Minuten lang aus seinem eigenen Speicher, auch wenn sie inzwischen gesperrt ist.
- **Vorschau-Links:** Sie zeigen alles, bis du sie zurückziehst oder sie ablaufen.

Verwandt: [../../core/CONTENT-ACCESS.md](../../core/CONTENT-ACCESS.md) · [RELEASES.md](RELEASES.md) · [REVIEW.md](REVIEW.md)
