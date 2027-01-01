# 365CMS: Admin: Formulare und Eingänge

> **Stand:** 2027-01-01 | **Version:** 4.5.2 | **Status:** Stable

## English (summary)

Forms are part of the core. *Forms → Forms* (`/admin/forms`, capability `manage_forms`) offers a builder with 15
field types (DE/EN labels, width, validation rules, conditional display, sorting by drag & drop or keyboard), ten templates and
per-form settings (recipients, also by a selection field, notification text, HTML emails, subject, confirmation mail, success message or redirect, spam level, storage, retention). *Content →
Submissions* (`/admin/form-submissions`, `view_form_submissions`) lists submissions with filters, detail view, status,
trash and CSV export. Forms are shown via the Editor.js block “Form”, at `/contact/<key>` and via the API
`POST /api/contact/<key>/submit`. File uploads are checked by content, stored in private storage and can only be
downloaded in the admin area. Since 4.4.0 a form can act as the withdrawal or cancellation function: a button on every page,
no login, immediate receipt with case number and time, linked to the order. Legal templates are not legal advice.

## Deutsch

### Formular anlegen

1. *Formulare → Formulare → Neues Formular*: Vorlage wählen, auf Wunsch eigener Titel und Schlüssel (Adresse
   `/contact/<schlüssel>`). Jedes neue Formular startet inaktiv.
2. Felder im Baukasten hinzufügen: Text, E-Mail, Telefon, URL, Zahl, Datum, Textbereich, Auswahl, Radio, Checkbox,
   Einwilligung, versteckt, Datei, Überschrift, Absatz. Je Feld Beschriftung DE/EN, Platzhalter, Hilfe, Pflicht,
   Breite und Prüfregeln (Länge, Muster, Min./Max., Datumsbereich, Dateitypen).
3. Einstellungen je Formular: Empfänger, Betreff, Bestätigungsmail, Erfolgsmeldung oder Weiterleitung, Spam-Stufe
   (Stufe „hoch“ verlangt zusätzlich das lokale Captcha des Core, `CaptchaService`, ohne Drittanbieter; seit 4.2.0),
   ob Eingänge gespeichert werden, Löschfrist.
4. Einbinden: Editor.js-Block *Formular* in Seite oder Beitrag (mit Server-Vorschau) oder Link auf `/contact/<schlüssel>`.

### Vorlagen (seit 4.4.0)

Kontakt, Dienstleistung und Angebot, Rückruf und Termin, Support, Feedback, Bewerbung, Sicherheitslücke melden, Auskunft und
Löschung (DSGVO), Vertrag widerrufen, Vertrag kündigen. Sie bringen Felder, Texte und Bestätigungsmail in Deutsch und Englisch
und, außer beim Kontaktformular, eine eigene Löschfrist mit. Rechtliche Vorlagen sind keine Rechtsberatung: Texte vor der
Veröffentlichung anwaltlich prüfen lassen.

### Bedingte Anzeige (seit 4.4.0)

Jedes Feld kann von anderen Feldern abhängen (alle Regeln oder eine genügt): gleich, ungleich, enthält, enthält nicht, größer,
kleiner, ausgefüllt, leer. Der Server wertet die Regeln selbst aus: Ausgeblendete Felder werden weder geprüft noch gespeichert.
Ohne JavaScript sind alle Felder sichtbar. Datei-Felder und Texte können ausgeblendet werden, aber keine Regel steuern.

### Benachrichtigung (seit 4.4.0)

- **Text der Benachrichtigung** je Formular; leer gilt die Vorlage aus den Einstellungen.
- **Mails als HTML senden**: Angaben als Tabelle, die Textfassung geht mit. Eingaben von Besuchern werden maskiert.
- **Empfänger nach Auswahl**: ein Auswahlfeld und je Zeile `wert = adresse@example.org, zweite@example.org`. Ohne Treffer gelten
  die Empfänger des Formulars.
- **Unbekannte Platzhalter** meldet das Speichern; in der Mail bleiben sie leer.

Zusätzliche Platzhalter: `{case_number}` (Vorgangsnummer) und `{received_at}` (Eingang mit Datum, Uhrzeit und Zeitzone).

### Widerruf und Kündigung (seit 4.4.0)

Für Websites, die an Verbraucher verkaufen. Die Vorlagen setzen unter *Einbinden → Verwendung* die Widerrufs- oder
Kündigungsfunktion. Solange ein solches Formular aktiv ist:

- steht auf jeder Seite „Vertrag widerrufen“ oder „Verträge hier kündigen“, erreichbar ohne Anmeldung. `cms-default` zeigt die
  Links in der Fußzeile (`FormCases::linksHtml()`), bei anderen Themes gibt sie der Core am Seitenende über `body_end` aus;
- führt der zweite Schritt über die Schaltfläche „Widerruf bestätigen“ oder „jetzt kündigen“;
- wird jeder Eingang gespeichert und sofort auf der Seite und per E-Mail bestätigt, mit Vorgangsnummer (`W-…`, `K-…`), Datum,
  Uhrzeit und Inhalt. Scheitert die E-Mail, sagt die Seite das. Eine Weiterleitung nach dem Absenden entfällt;
- sucht der Core Bestellung und Paket zur angegebenen Nummer. Ob sie gefunden wurden, steht nur im Admin. In
  *Mitgliederbereich → Abonnement* ist die Nummer im Link schon enthalten.

Der Eingang ändert weder Bestellung noch Abo; das bleibt eine Entscheidung im Admin. Mitglieder können diese Eingänge nicht selbst
löschen. Abschalten: Formular auf inaktiv stellen. Erweiterungen nutzen den Hook `cms_form_case_received`.

Globale Standards (Absender, Empfänger, Datenschutz-Link, Einwilligungstext, Upload-Grenzen, Löschfrist, Darstellung)
stehen unter *Formulare → Einstellungen*.

### Datei-Uploads

| Regel | Wert |
|---|---|
| Erlaubte Endungen | je Feld; Obergrenze ist die globale Liste (Standard: pdf, jpg, jpeg, png, gif, webp, txt, csv, docx, xlsx, odt, ods) |
| Immer gesperrt | ausführbare und aktive Inhalte (PHP, HTML, SVG, JavaScript, Skripte, Programme …), auch wenn eingetragen |
| Größe | je Feld (KB); global höchstens 5 MB als Standard, einstellbar bis 50 MB |
| Anzahl | je Feld 1–10 Dateien |
| Prüfung | Endung **und** Inhalt (`finfo`): eine als `.png` getarnte PHP-Datei wird abgelehnt |
| Ablage | privater Speicher `forms/uploads/<zufallsname>`, nicht per Adresse erreichbar |
| Abruf | nur im Admin unter *Eingänge* (Recht `view_form_submissions`), als Download mit `nosniff` und ohne Cache |

Der Browser prüft Typ, Größe und Anzahl schon vor dem Absenden; der Server prüft unabhängig davon erneut. Fehler
erscheinen am Feld und in der Zusammenfassung oberhalb des Formulars.


### Spamschutz

Der Grenzwert für Absendungen gilt ab Stufe „Standard“, bei Formularen mit Datei-Feld auch auf Stufe „Niedrig“ (seit 4.4.0; dort
mit 5 statt 0). Widerruf und Kündigung weist keine Wortliste ab, und ein
ausgefülltes Fallenfeld führt dort zu einer sichtbaren Meldung statt zu einer vorgetäuschten Bestätigung.

### Eingänge

Liste mit Formularfilter, Status (neu, gelesen, erledigt), Suche, Sammelaktionen, Papierkorb und CSV-Export (Zellen mit Formelschutz über `CsvExchange::sanitizeCell()`, seit 4.2.20 auch bei führenden Leerzeichen und Vollbreiten-Zeichen).
Der CSV-Export enthält alle Eingänge des Filters außerhalb des Papierkorbs in der Reihenfolge der Liste (neueste zuerst) und liest sie seit 4.3.5 in Stapeln zu 500, weitergeblättert über Eingangsdatum und ID statt über einen Versatz: Die Laufzeit wächst linear mit der Zahl der Eingänge (150.000 Eingänge auf MySQL 8.0: rund 4 s statt Abbruch nach über 200 s), und Eingänge, die während des Exports eintreffen oder gelöscht werden, verschieben die Stapel nicht mehr (keine doppelten oder fehlenden Zeilen). Die Liste liest Formulartitel ohne Verknüpfung der Tabellen, damit auch MySQL 8.0 bei wenigen Formularen die Reihenfolge aus dem Index nimmt.
Detailansicht mit allen Angaben, Anhängen und Einwilligung. Endgültiges Löschen entfernt auch die Dateien.

### Datenschutz

- **Datenschutz-Link der Einwilligung (seit 4.3.6):** Das Feld *Datenschutz-Link* ist standardmäßig leer; dann verlinkt die
  Einwilligung die unter *Einstellungen → Rechtstexte* zugeordnete, veröffentlichte Datenschutzerklärung (`privacy_page_id`).
  Eine eingetragene Adresse gilt, wenn sie extern ist oder auf eine veröffentlichte Seite zeigt. Ohne beides steht der
  Einwilligungstext ohne Link (vorher fest `/datenschutz`, auf frischen Installationen eine 404-Seite). Die Zuordnung der
  Datenschutzerklärung trägt ihre Adresse auch hier ein. Newsletter-Anmeldung, Cookie-Banner und Registrierung nutzen
  denselben Helfer (`Legal\LegalPageLinks::privacyUrl()`).
- Keine IP-Adressen und User-Agents in Eingängen.
- Löschfrist global (Standard 365 Tage, 7–3650) und je Formular; der tägliche Cron löscht ältere Eingänge samt
  Dateien (Regel `forms.submissions` unter *Einstellungen → Löschfristen*, [DATA-RETENTION.md](../legal/DATA-RETENTION.md)).
- DSGVO-Auskunft und -Löschung beziehen Eingänge über die E-Mail-Adresse ein; Mitglieder sehen ihre Anfragen unter
  *Kontaktanfragen*.

### Dateien

`CMS/admin/forms.php`, `CMS/admin/form-submissions.php`, `CMS/core/Services/Forms/*`,
`CMS/core/Services/FeatureHooks/FormHooks.php`
