# 365CMS Projektdokumentation | Admin: E-Rechnung

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** veröffentlicht
> **Route:** `/admin/invoices` | **Capability:** `invoices.view` (Liste, Abruf), `invoices.manage` (Erstellen, Storno), `manage_settings` (Karte „E-Rechnung“, Muster) | **CSRF-Aktion:** `admin_invoices`

## English (summary)

Since 4.6.0, 365CMS can issue invoices as ZUGFeRD 2.6 (PDF/A-3 with embedded XML) or XRechnung 3.0 (XML). This is off by default. Set it up under *Abos → Rechnungen*, card *E-Rechnung*: fill in the sender details, check them, look at a sample, then switch it on. It cannot be switched on while details are missing. Each invoice can also be issued in a chosen format, even while the setting is off. Receiving e-invoices, Peppol and UBL are not included. The deadlines below describe the German rules in general and are not legal or tax advice.

## Deutsch

### Einrichten

1. Datenbank-Update ausführen unter *Updates*. Vorher lässt sich die E-Rechnung nicht einschalten.
2. *Abos → Rechnungen* öffnen. In der Karte *Einstellungen* den Absender eintragen: Name, Anschrift, Steuernummer oder USt-IdNr. Leere Felder kommen aus dem Rechtstexte-Profil.
3. In der Karte *E-Rechnung* Land, Ansprechpartner und Telefon ergänzen. Telefon, Ansprechpartner und E-Mail sind nur für XRechnung Pflicht. Das gewählte Land steht auf E-Rechnungen im PDF und im XML, auch wenn in der Anschrift ein anderes eingetragen ist.
4. *Angaben prüfen* zeigt, was fehlt, und speichert nichts. Die Liste in der Karte führt zu jedem Feld.
5. *Muster ansehen* öffnet eine ZUGFeRD-Rechnung an einen erfundenen Kunden, auf Wunsch auch das XML. Das Muster nutzt die gespeicherten Angaben. Es verbraucht keine Nummer und wird weder gespeichert noch verschickt.
6. Unter *E-Rechnungen ausstellen* „Für Geschäftskunden in Deutschland“ oder „Für alle Kunden“ wählen und speichern. Fehlt eine Angabe oder gelingt das Muster nicht, bleibt alles wie vorher, und die Meldung nennt den Grund.
7. Nur bei Bedarf *XRechnung auf Wunsch anbieten*. Kunden können sie dann in der Kasse wählen und geben dabei ihre Referenz an, Behörden die Leitweg-ID.
8. Datenschutzerklärung ergänzen: Die Kasse speichert jetzt auch Kundentyp, USt-IdNr., Referenz und gewünschtes Format. Die Vorlage unter *Einstellungen → Rechtstexte* enthält dazu einen Absatz, solange E-Rechnungen eingeschaltet sind und im Profil ein Shop oder Zahlungsanbieter eingetragen ist. Ein schon gespeicherter Text ändert sich nicht von selbst. Der Absatz ersetzt keine rechtliche Prüfung.

Nach dem Einschalten fragt die Kasse, ob jemand als Unternehmen oder als Privatperson bestellt. Vorhandene Rechnungen bleiben unverändert.

Fehlt später eine Angabe, etwa weil die Anschrift gelöscht wurde, steht über der Liste eine Warnung. Solange entsteht keine E-Rechnung, und das CMS stellt auch kein einfaches PDF als Ersatz aus.

### Rechnungen in der Verwaltung

- **Liste:** Die Spalte *Format* zeigt ZUGFeRD, XRechnung oder PDF. Weicht das Format vom üblichen ab, steht der Grund dabei. Der Filter *Alle Formate* grenzt ein (`?einvoice=pdf`, `zugferd`, `xrechnung`). Spalte und Filter erscheinen, sobald E-Rechnungen eingeschaltet sind oder es welche gibt.
- **Abruf:** *PDF* und *XML* in der Zeile. Bei ZUGFeRD steckt dasselbe XML im PDF. Bei XRechnung ist das XML die Rechnung, das PDF dient zum Lesen.
- **Fehlende Angaben:** Bezahlte Bestellungen, für die keine Rechnung entstehen konnte, stehen unter *Rechnung für Bestellung erstellen*. *Angaben ergänzen* öffnet das Formular.
- **Rechnung erstellen:** *Empfänger und Format ändern* öffnet alle Angaben zur Bestellung: Kundentyp, Anschrift, E-Mail, USt-IdNr., Referenz, Steuermodus und Format. „Automatisch“ nennt das Format und den Grund. *Prüfen* erstellt noch nichts. Änderungen gelten nur für diese Rechnung, nicht für die Bestellung.
- **Als einfaches PDF:** Nur mit Bestätigung, wenn sonst eine E-Rechnung entstünde. Der Schritt steht im Audit-Protokoll (`invoices.plain_pdf`).
- **Stornieren und neu ausstellen:** In der Zeile unter *Stornieren …*. Fehlt für die neue Rechnung eine Angabe, wird nichts storniert. Sonst entstehen eine Storno-Rechnung und eine neue Rechnung mit eigener Nummer für denselben Leistungszeitraum. Der Leistungszeitraum lässt sich dabei nicht ändern.
- **Storno:** Im Format der ursprünglichen Rechnung. Beim Storno eines einfachen PDF ist ZUGFeRD wählbar.

Mitglieder laden PDF und XML unter `/member/subscription/invoices`. Sie sehen nur ihre eigenen Rechnungen.

### Fristen

Stand Januar 2027, allgemein für Rechnungen zwischen Unternehmen in Deutschland (§ 14 und § 27 Abs. 38 UStG). Die Angaben stammen aus Fachbeiträgen, nicht aus den amtlichen Texten selbst. Das ist keine Rechts- oder Steuerberatung. Kläre mit deiner Steuerberatung, was für dich gilt.

| Umsatz ausgeführt | Einfaches PDF noch möglich |
|---|---|
| 2025 und 2026 | ja, wenn die Rechnung bis 30.06.2027 ausgestellt und beim Kunden ist; der Umsatz spielt keine Rolle |
| 2027, Umsatz im Vorjahr bis 800.000 Euro | ja, bis 31.12.2027 |
| 2027, Umsatz im Vorjahr über 800.000 Euro | nein |
| ab 2028 | nein |

Die Frist gilt auch, wenn du eine Rechnung stornierst und neu ausstellst. Ein PDF braucht laut Fachbeiträgen das Einverständnis des Kunden, eine E-Rechnung im Rahmen der Pflicht nicht.

Nicht betroffen sind laut Fachbeiträgen Rechnungen bis 250 Euro, Rechnungen von Kleinunternehmern, Rechnungen an Privatpersonen und Rechnungen an Kunden im Ausland. E-Rechnungen sind dort trotzdem möglich. Die Einstellung „Für Geschäftskunden in Deutschland“ stellt auch kleine Beträge als ZUGFeRD aus, wenn die Anschrift vollständig ist.

Läuft ein Jahresabo über den Jahreswechsel, hängt es vom Einzelfall ab, welcher Zeitpunkt zählt. Frage dazu deine Steuerberatung.

### Übergang bei ausgeschalteter E-Rechnung

Auch mit der Einstellung „Aus“ lässt sich eine einzelne Rechnung als ZUGFeRD oder XRechnung ausstellen:

- **Noch keine Rechnung:** Unter *Rechnung für Bestellung erstellen* die Bestellung wählen, *Empfänger und Format ändern*, das Format wählen, erstellen. Erstellt die Automatik Rechnungen schon beim Zahlungseingang, geht es nur über den zweiten Weg.
- **Schon ein PDF verschickt:** In der Zeile *Stornieren …* öffnen, dann *Stornieren und neu ausstellen* und das Format wählen. Das alte PDF bleibt gespeichert und gilt als storniert.

Kommen solche Fälle öfter vor, ist das Einschalten einfacher. Der Hinweis über der Liste lässt sich für die ganze Website ausblenden. Die Fristen stehen weiter in der Karte.

### Grenzen

- Kein Empfang von E-Rechnungen. Laut Fachbeiträgen muss jedes Unternehmen in Deutschland sie seit 2025 annehmen können; dafür reicht ein E-Mail-Postfach.
- Kein Peppol, kein UBL, keine weiteren ZUGFeRD-Profile und keine Übertragung an Portale von Behörden. Die XML-Datei einer XRechnung reichst du dort selbst ein.
- Eine USt-IdNr. prüft das CMS nur auf die richtige Schreibweise, nicht bei einer Behörde.
- E-Rechnungen mit Reverse Charge gibt es nur für Kunden in der EU mit einer USt-IdNr. aus der EU, nicht mit einer Nummer aus der Schweiz, Großbritannien oder Nordirland.
- Kein einfaches PDF als Ersatz: Scheitert eine E-Rechnung, bleibt die Bestellung ohne Rechnung in der Liste.
- Nur Euro: Legt ein Plugin eine Bestellung in einer anderen Währung an und soll sie eine E-Rechnung bekommen, entsteht keine Rechnung. Die Bestellung bleibt in der Liste.
- Zeichen, die der Schrift im PDF fehlen, erscheinen dort als „?“. Das XML enthält sie.

### Technik

`CMS\Services\Payments\EInvoice\EInvoiceSetup` liefert Prüfliste und Muster und prüft vor dem Einschalten. Ansichten: `CMS/admin/views/subscriptions/invoices-einvoice.php` (Karte) und `invoices-form.php` (Formular). Muster: `GET /admin/invoices?sample=zugferd`, `zugferd-xml` oder `xrechnung`. Regeln, Ablage und Datenmodell stehen in [INVOICES.md](INVOICES.md).

### Verwandte Dokumente

[INVOICES.md](INVOICES.md) · [ORDERS.md](ORDERS.md) · [../legal/LEGAL.md](../legal/LEGAL.md) · [../../member/MEMBER-ROUTES.md](../../member/MEMBER-ROUTES.md)
