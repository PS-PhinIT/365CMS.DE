# 365CMS Projektdokumentation | Admin: Rechnungen

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** veröffentlicht
> **Route:** `/admin/invoices` | **Capability:** `invoices.view` (Seite, lesend), `invoices.manage` (Erstellen, Storno, Mail), `manage_settings` (Einstellungen) | **CSRF-Aktion:** `admin_invoices`

## English (summary)

Legally compliant invoices for German VAT law (§ 14 UStG). An invoice is created automatically when a payment arrives (`cms_payment_succeeded`) or a subscription is renewed (`cms_subscription_renewed`), and manually in the admin for any paid order (e.g. purchase on account). Numbers come from a gap-free sequence per format (default `RE-{YYYY}-{NNNNN}`, one counter per year), allocated in one database transaction with a lock on `invoice_sequences` (`SELECT … FOR UPDATE`) together with the PDF, the file and the invoice row; if any step fails everything is rolled back, so no number is lost, and numbers are never reused. Invoice data is frozen as a JSON snapshot, the PDF (Dompdf via `PdfService`) is stored in private storage under `invoices/{yyyy}/` outside the web root and its SHA-256 is checked on every download. Corrections only by a cancellation invoice with its own number and a reference. Mandatory fields are checked before a number is allocated (incl. small-business note § 19 UStG, reverse charge, small-amount invoices ≤ 250 €). The PDF is mailed through the mail queue. Members see their invoices at `/member/subscription/invoices` and download them at `/member/invoices/{id}` (owner only). Since 4.6.0 invoices can be issued as ZUGFeRD 2.6 (PDF/A-3 with embedded XML) or XRechnung 3.0; this is off by default. Invoices are kept for 8 years (until 4.5.4 the texts said 10): GDPR deletions only set a restriction flag.

## Deutsch

### Wann entsteht eine Rechnung?

| Anlass | Auslöser | Leistungszeitraum |
|---|---|---|
| Zahlungseingang einer Erstbestellung | Hook `cms_payment_succeeded(int $orderId, string $provider, array $event)` aus Bereich 5a | ab Zahlungsdatum (`paid_at`) bis zum Kalendertag vor dem Folgetermin, ein Abrechnungszeitraum (`billing_cycle`; einmalig = Leistungsdatum) |
| Abo-Verlängerung | Hook `cms_subscription_renewed(int $subscriptionRowId, int $userId, int $renewalOrderId, int $periodEndTimestamp, bool $testMode)`: eigene bezahlte Zeile in `orders` | Periodenende minus Abrechnungszeitraum bis Periodenende |
| Manuell (z. B. Rechnungskauf) | *Abos → Rechnungen → Rechnung für Bestellung erstellen* | wie Erstbestellung |

- Nur für **bezahlte** Bestellungen (`paid`, `confirmed`, `completed`).
- **Idempotent:** Hat eine Bestellung schon eine nicht stornierte Rechnung, entsteht keine zweite, auch nicht bei doppelt zugestellten Zahlungsereignissen oder zwei gleichzeitigen Anfragen (Prüfung nach der Sperre des Nummernkreises).
- Beträge stammen aus der eigenen Bestellung (`amount` = netto, `tax_amount`, `total_amount`, `currency`), nie aus dem Zahlungsereignis. Netto + Steuer ≠ Brutto → keine Rechnung.
- **Steuersatz auf der Rechnung:** der unter *Pakete* eingestellte Satz, wenn die berechnete Steuer dazu passt (Abweichung nur durch Rundung auf Cent), sonst der nächste passende ganze Satz, sonst der aus den Beträgen errechnete (`InvoiceService::taxRate()`). Bis 4.4.5 wurde immer zurückgerechnet; bei kleinen Beträgen stand dann etwa 19,07 % auf der Rechnung. Bereits erstellte Rechnungen bleiben unverändert.
- Schalter *Automatik* in den Einstellungen: aus = nur manuell.
- **Testmodus der Zahlungen:** Zahlungen und Verlängerungen, die im Testmodus eingehen, erzeugen keine automatische Rechnung (Eintrag im Kanal `invoices`). Testkäufe verbrauchen so keine Nummer im fortlaufenden Kreis. Eine Rechnung für eine Testbestellung lässt sich bei Bedarf manuell erstellen.

### Nummernkreis

- **Format** je Rechnungsart (Einstellung): Platzhalter `{YYYY}`, `{YY}`, `{MM}` und genau ein Zähler `{NNN}` … `{NNNNNNNNNN}` (Stellen = Mindestlänge, der Zähler wird nie abgeschnitten). Erlaubt sind außerdem Buchstaben, Ziffern und `- _ / .`; höchstens 40 Zeichen.
- **Nummernkreis** = Format mit aufgelösten Datumsplatzhaltern (`RE-2026-#`). Mit `{YYYY}` beginnt jedes Jahr neu, ohne Datumsplatzhalter läuft die Nummer über die Jahre durch.
- **Startnummer** gilt nur für *neue* Kreise (z. B. Übernahme aus einem Altsystem). Ein laufender Kreis zählt nie zurück.
- **Storno-Rechnungen** haben ein eigenes Format (Standard `ST-{YYYY}-{NNNNN}`). Gleiches Format wie Rechnungen = gemeinsamer Kreis.
- **Lückenlos:** Sperre auf die Zeile in `invoice_sequences` (`SELECT … FOR UPDATE`), dann Pflichtangaben, PDF, Datei, Rechnungszeile und Zählererhöhung (mit Vergleich des alten Werts) in **einer** Transaktion. Scheitert ein Schritt (z. B. Dompdf), wird alles zurückgerollt und die Datei entfernt; die Nummer bleibt frei. Läuft der Aufruf bereits in einer Transaktion (z. B. im Zahlungsablauf), nutzt der Dienst einen Savepoint.
- **Gleichzeitige Vergaben (seit 4.2.10):** Die Zeile eines neuen Kreises entsteht vor der Transaktion; gleichzeitige Rechnungen geraten dadurch nicht mehr in einen Deadlock. Innerhalb einer fremden Transaktion (Webhook) legt der erste Beleg die Zeile per Upsert an statt mit einer Lückensperre.
- **Nie wiederverwendet:** Der Zähler sinkt nie; `UNIQUE (invoice_number)` und `UNIQUE (sequence_key, sequence_number)` sichern zusätzlich in der Datenbank ab. Die Vorschau *Nächste Nummer* vergibt nichts.

### Pflichtangaben (§ 14 Abs. 4 UStG)

Vor der Vergabe prüft `InvoiceService::missingMandatoryFields()`; fehlt etwas, entsteht keine Rechnung (Admin-Meldung bzw. Protokoll `invoices`) und es wird **keine Nummer verbraucht**.

| Angabe | Quelle |
|---|---|
| Name und Anschrift des Leistenden | Einstellungen *Absender*, sonst Rechtstexte-Profil (`legal_profile_company_name` + Rechtsform bzw. Inhaber, Straße, PLZ, Ort, Land) |
| Steuernummer **oder** USt-IdNr. des Leistenden | Einstellung *Steuernummer* bzw. *USt-IdNr.* (sonst `legal_profile_vat_id`) |
| Name und Anschrift des Empfängers | Bestellung (`company`, `forename`/`lastname`, `street`, `zip`, `city`, `country`) |
| Ausstellungsdatum, Rechnungsnummer | Vergabe |
| Menge und Art der Leistung | „Abonnement „Paket“: monatlich/jährlich/einmalig“, Menge 1 |
| Leistungszeitpunkt/-zeitraum | siehe oben |
| Entgelt nach Steuersätzen, Steuersatz, Steuerbetrag | Bestellung |
| Hinweis bei Steuerbefreiung | *Kleinunternehmer:* fester Text „Gemäß § 19 UStG wird keine Umsatzsteuer berechnet …“; *Reverse Charge:* „Steuerschuldnerschaft des Leistungsempfängers …“ + USt-IdNr. des Empfängers (Pflicht); *Regelbesteuerung mit 0 %:* Einstellung *Hinweis bei 0 %* (Pflicht) |

- **Steuermodus** (Einstellung): Regelbesteuerung, Kleinunternehmer (§ 19 UStG: Brutto = Entgelt, keine Steuer ausgewiesen; seit 4.4.6 rechnet auch die Kasse ohne Mehrwertsteuer und nennt § 19 UStG) oder Reverse Charge. Reverse Charge wird außerdem automatisch gewählt, wenn die Bestellung keine Umsatzsteuer enthält und der Kunde im EU-Ausland mit USt-IdNr. sitzt (USt-IdNr. aus `contact_data` `vat_id`/`ust_id`, im Admin-Formular auch direkt). Eine USt-IdNr., die der Kunde im Bestellablauf angibt (seit 4.6.0, in `contact_data` zusammen mit `customer_type`), löst das nicht aus, solange der *Hinweis bei 0 %* gesetzt ist: Die Steuerbefreiung bleibt. Eine in der Verwaltung eingetragene Nummer wirkt wie bisher. Reverse Charge mit berechneter Steuer wird abgelehnt. Fehlt die eigene USt-IdNr., weist *Abos → Rechnungen* darauf hin; die Rechnung entsteht trotzdem.
- **Wechsel des Steuermodus bei laufenden Abos (seit 4.4.6):** Der abgebuchte Gesamtbetrag bleibt gleich. Als Kleinunternehmer enthält die Bestellung zur Verlängerung keine Steuer mehr; nach dem Wechsel zur Regelbesteuerung wird die Steuer mit dem eingestellten Satz aus dem Gesamtbetrag herausgerechnet, wenn die vorige Zahlung als Kleinunternehmer abgerechnet wurde.
- **Kleinbetragsrechnung** (§ 33 UStDV): bis 250 € brutto ohne vollständige Empfängeranschrift erlaubt (dann auch ohne Steuernummer); das PDF trägt den Hinweis. Darüber ist die Anschrift Pflicht.
- Im Fuß zusätzlich Kontakt, Geschäftsführung, Registergericht/-nummer (Rechtstexte-Profil), Bankverbindung und eine optionale Fußzeile.

### E-Rechnung (seit 4.6.0)

Einrichtung, Fristen und Bedienung stehen in [E-INVOICES.md](E-INVOICES.md).

Ab Werk aus. Dann bleiben Snapshot, PDF und Mail wie in 4.5.4. Die Einstellung `einvoice_mode` kennt `off`, `business` (Geschäftskunden in Deutschland) und `all` (alle Kunden). Über das Format entscheidet nur `EInvoicePolicy::decide()`:

| Lage | `business` | `all` |
|---|---|---|
| Unternehmen in Deutschland | ZUGFeRD | ZUGFeRD |
| Unternehmen in Deutschland wünscht XRechnung, `einvoice_allow_xrechnung` an | XRechnung; ohne Referenz keine Rechnung | ebenso |
| Privatperson | PDF | ZUGFeRD |
| Kunde im Ausland | PDF | ZUGFeRD |
| Ausland mit USt-IdNr., Bestellung mit Umsatzsteuer | PDF mit Hinweis | keine Rechnung durch die Automatik |
| Reverse Charge außerhalb der EU | PDF | keine Rechnung durch die Automatik |
| Absender Kleinunternehmer | PDF | ZUGFeRD |
| Kleinbetrag ohne vollständige Anschrift | PDF | PDF |
| 0 % ohne *Hinweis bei 0 %* | keine Rechnung | keine Rechnung |

- **Kundentyp:** Angabe aus dem Bestellablauf (`customer_type`), sonst aus der Firma abgeleitet (`type_source` = `derived`).
- **Fehlende Angaben:** `EInvoiceRules` prüft vor der Vergabe. Fehlt etwas, entsteht keine Rechnung und keine Nummer ist verbraucht. Das CMS weicht nie von selbst auf ein einfaches PDF aus. Die Bestellung steht unter *Rechnung für Bestellung erstellen* mit der fehlenden Angabe, und der Alarm `payment.invoice_failed:<bestellung>` weist darauf hin.
- **Als einfaches PDF:** nur ausdrücklich je Rechnung (`einvoice` = `pdf`). Der Schritt steht als `invoices.plain_pdf` im Audit-Protokoll.
- **Ablage:** `invoices/{yyyy}/` enthält neben dem PDF eine gleichnamige XML-Datei. Beide haben eine eigene SHA-256. Bei ZUGFeRD steckt dieselbe Datei als `factur-x.xml` im PDF/A-3. Bei XRechnung ist nur das XML die Rechnung, das PDF trägt den Hinweis „Ansicht zur elektronischen Rechnung …“.
- **Mail:** ein Anhang, bei ZUGFeRD das PDF, bei XRechnung das XML. Der Text nennt das Format. Eine veränderte Datei wird nicht verschickt.
- **Storno:** im Format der ursprünglichen Rechnung, unabhängig von der heutigen Einstellung, auch bei Erstattungen über den Anbieter. Zu einem einfachen PDF ist ZUGFeRD wählbar.
- **Stornieren und neu ausstellen:** `cancelAndReissue()` storniert und stellt für dieselbe Bestellung und denselben Leistungszeitraum neu aus. Scheitert der zweite Schritt an Angaben, bleibt das Storno bestehen und die Bestellung in der Liste.
- **Zeichen ohne Glyphe:** Kann die Schrift des PDF ein Zeichen nicht darstellen (etwa Chinesisch), steht dort „?“. Das XML behält das Original. Die betroffenen Felder nennt `einvoice_glyphs`.
- **Ältere Rechnungen** bleiben unverändert und erhalten kein XML.

### Unveränderlich, Ablage, Download

- Beim Erstellen werden alle Angaben als **Snapshot** (`snapshot_json`, Version 1; bei eingeschalteter E-Rechnung Version 2) und als PDF festgeschrieben; spätere Änderungen an Bestellung, Paket oder Absender wirken nicht zurück.
- PDF: `PdfService::generateFromHtml()` (Dompdf, ohne Remote-Zugriff und ohne Skripte, seit 4.3.6 mit chroot nur auf `uploads/` und `assets/`), Schrift DejaVu Sans. Seit 4.3.0 brechen überlange Wörter (Firmenname, Paketname, Bestellnummer, Fußnote) in Tabellenzellen und Absätzen um (`overflow-wrap: anywhere`), statt über den Seitenrand zu laufen; Beträge bleiben ganz. Monatliche und jährliche Leistungszeiträume enden am Monatsletzten, nicht im Folgemonat (31.01. bis 27.02., siehe [PAYMENTS.md](PAYMENTS.md#zeitzonen)). Ablage `PrivateStorageService` → `invoices/{yyyy}/<Nummer>-<zufällig>.pdf` (gesperrt per `.htaccess`, empfohlen außerhalb des Webroots über `CMS_PRIVATE_PATH`). Dateien werden exklusiv angelegt, nie überschrieben.
- **SHA-256** in `pdf_sha256`; jeder Download vergleicht die Datei, verändert → kein Download, Fehler im Protokoll `invoices`.
- **Korrektur nur per Storno-Rechnung:** *Stornieren …* in der Liste (Grund erscheint auf dem PDF). Die Storno-Rechnung hat eine eigene Nummer, verweist auf Nummer und Datum der Rechnung (`cancels_invoice_id`, Text im PDF), trägt die negativen Beträge und gehört demselben Konto. Je Rechnung genau ein Storno, keine Storno-Rechnung einer Storno-Rechnung. Danach kann für die Bestellung eine neue Rechnung erstellt werden.

- **Dateien ohne Rechnung (seit 4.6.0):** Bricht PHP mitten in der Vergabe hart ab, können PDF oder XML ohne Rechnung liegen bleiben. Die Seite *Rechnungen* nennt dann ohne Filter auf der ersten Seite der Liste Zahl und Namen, sobald die Dateien älter als eine Stunde sind. Gelöscht wird nichts von selbst: Mit `invoices.manage` lassen sich Dateien auswählen und nach einer Bestätigung entfernen, höchstens 100 je Vorgang. Jede wird davor noch einmal geprüft, die Namen stehen im Audit-Protokoll (`invoices.remove_files`).
  **Vorsicht nach dem Einspielen einer älteren Datenbank ohne die Dateien:** Dann fehlen die Zeilen neuerer Rechnungen, ihre Dateien liegen aber noch da. Diese Rechnungen haben die Kunden schon, du musst sie aufbewahren. Entferne in diesem Fall nichts, auch nicht, wenn zwei Installationen denselben Ordner benutzen.

### Rechte

| Wer | Was |
|---|---|
| Mitglied | `/member/subscription/invoices` (auch `/member/invoices`): eigene Rechnungen; Download `GET /member/invoices/{id}` nur für den Eigentümer (`user_id` der Bestellung), nicht bei Sperrvermerk. Fremde oder unbekannte IDs → 404. XML der E-Rechnung: `GET /member/invoices/{id}/xml` mit denselben Prüfungen, ohne XML 404 |
| Admin oder delegierte Rolle mit `invoices.view` | `/admin/invoices` lesend: alle Rechnungen inkl. gesperrter, Download `?download=<id>`, XML `?xml=<id>` (seit 4.6.0), DSGVO-Exporte |
| zusätzlich `invoices.manage` | Rechnung für eine Bestellung erstellen, Storno-Rechnung erstellen, Mail erneut senden, Dateien ohne Rechnung entfernen |
| zusätzlich `manage_settings` | Einstellungen (Nummernkreis, Steuermodus, Absender, Automatik), Karte *E-Rechnung* mit Muster (`?sample=…`) |

Seit 4.3.6 (Audit 4.3.6 ACCESS-06, Entscheidung F8-10) prüft die Seite das Recht je Aktion: Ohne `invoices.manage` bzw. `manage_settings` blendet sie die Formulare aus und weist ein trotzdem gesendetes POST mit „Keine Berechtigung …“ ab. Bis 4.3.5 erlaubte `invoices.view` alle vier Schreibaktionen. Die Rolle `admin` hat alle drei Rechte; anderen Rollen wird `invoices.manage` nicht automatisch erteilt. Wer einer Rolle bisher `invoices.view` für die Buchhaltung gegeben hat, ergänzt unter *Benutzer → Rollen & Rechte* (Gruppe *payments*) `invoices.manage`.

Jedes POST-Formular trägt das CSRF-Token `admin_invoices`; keine Inline-Skripte (CSP). Erstellen, Storno und Einstellungen landen im Audit-Protokoll (`invoices.*`).

### Mail

Nach dem Erstellen geht eine Mail mit dem PDF als Anhang an die E-Mail der Bestellung, über die Mail-Warteschlange (`MailService::queueWithAttachment()`), bei abgeschalteter Warteschlange direkt. Abschaltbar in den Einstellungen und je manueller Aktion; *Mail* in der Liste sendet erneut. E-Rechnungen: siehe oben.

### Aufbewahrung und Datenschutz

- Rechnungen werden **nie gelöscht**: weder vom Dienst noch durch die Datenaufbewahrung (Regel `invoices.archive`, Frist 0 = keine automatische Löschung; Aufbewahrung 8 Jahre ab Ende des Ausstellungsjahres, § 147 AO, § 14b UStG). Bis 4.5.4 nannten Hinweise und Vorlage zehn Jahre.
- **DSGVO-Löschantrag** (`dsgvo_delete_data`) und **Löschen eines Kontos** (`cms_user_deleted`): Rechnungen und PDFs bleiben, erhalten aber einen **Sperrvermerk** (`restricted_at`, Art. 18 i. V. m. Art. 17 Abs. 3 lit. b DSGVO). Gesperrte Rechnungen erscheinen nicht mehr im Mitgliederbereich, nur noch für Admins mit `invoices.view` (Kennzeichnung *Gesperrt*). Die Tabellen haben keinen Fremdschlüssel auf `users`, nichts wird kaskadierend gelöscht.
- **Käufe ohne Konto (seit 4.4.6):** Ein Löschantrag sperrt auch Rechnungen ohne Konto, deren Bestellung die geprüfte E-Mail-Adresse des Antrags trägt, wie sie die Auskunft zuordnet. Rechnungen eines anderen Kontos bleiben unberührt.
- **DSGVO-Auskunft** (`dsgvo_export_data`, *Einstellungen → Auskunft & Löschen* → abschließen): alle Rechnungen der Person, auch gesperrte, zugeordnet über das Konto oder die E-Mail der Bestellung, als JSON mit Rechnungsdaten (`InvoicePrivacy`, privater Speicher `invoices/privacy-exports/`, Download unter *Abos → Rechnungen*, Löschung nach 30 Tagen). Die Selbstauskunft im Mitgliederbereich enthält den Schlüssel `invoices`.
- **Datenschutzerklärung:** Die Vorlage unter *Rechtstexte* nennt im Abschnitt „Vertrags- und Zahlungsabwicklung“ die achtjährige Aufbewahrung (§ 147 AO, § 14b UStG, § 257 HGB) und die Sperrung statt Löschung; bestehende Texte neu erzeugen. Seit 4.6.0 nennt sie bei eingeschalteter E-Rechnung auch Kundentyp, USt-IdNr., Referenz und Wunschformat aus der Kasse.
- **Webhook** `invoice.created` (`invoice_id`, `type`, `order_id`) für ausgehende Webhooks (*Einstellungen → Webhooks*).

### Einstellungen (`invoices.*`)

`number_format`, `cancellation_format`, `start_number`, `tax_mode` (`standard` | `small_business` | `reverse_charge`), `exempt_note`, `auto_create`, `send_mail`, Absender `sender_name`, `sender_street`, `sender_zip`, `sender_city`, `sender_country`, `sender_email`, `tax_number`, `vat_id`, `bank_name`, `iban`, `bic`, `footer_note`. Seit 4.6.0 dazu `einvoice_mode` (`off` | `business` | `all`, Vorgabe `off`), `einvoice_allow_xrechnung` (`0`), `sender_country_code` (ISO 3166-1, leer = aus dem Land abgeleitet), `sender_contact` und `sender_phone` (leer = Telefon aus dem Rechtstexte-Profil) und `einvoice_hint_hidden` (Hinweis über der Liste ausgeblendet). Leere Absenderfelder übernehmen das Rechtstexte-Profil (*Einstellungen → Rechtstexte*); die Seite zeigt je Feld den wirksamen Wert und warnt bei fehlenden Pflichtangaben.

### Liste

Die Rechnungsliste blättert auf dem Server: 50 je Seite (`?per_page=100` oder `200`), neueste zuerst, `?page=<n>`; die Suche nach der Nummer bleibt beim Blättern und nach einer Aktion erhalten. Bis 4.4.5 zeigte sie fest die neuesten 200. *Rechnung für Bestellung erstellen* bietet die neuesten 200 bezahlten Bestellungen ohne gültige Rechnung an.

### Technik

- `CMS\Services\Payments\InvoiceService`: Nummernkreis, Snapshot, PDF, Ablage, Storno, Rechte, Einstellungen; Datenbank, Uhr, Ablage, PDF-Erzeuger, Mailversand und Einstellungen per Konstruktor ersetzbar. `InvoiceService::schemaQueries()` liefert die CREATE-Statements.
- `InvoiceService` seit 4.6.0: `previewForOrder()` (Format, Grund und fehlende Angaben ohne Vergabe), `cancelAndReissue()`, `xmlDownloadFor()`; `createForOrder()` nimmt `einvoice`, `customer` (Angaben nur für diese Rechnung) und `service_period`; die Liste filtert mit `einvoice` = `pdf`, `zugferd` oder `xrechnung`. Für die Verwaltung: `recipientForOrder()` (Angaben der Bestellung zum Vorbelegen), `einvoiceInput()` und `storeSettings()` (Karte „E-Rechnung“), `sampleSnapshot()` (Muster).
- `CMS\Services\Payments\EInvoice\EInvoiceSetup`: Prüfliste, Muster und Prüfung vor dem Einschalten.
- `CMS\Services\Payments\InvoiceAlerts`: Alarme `payment.invoice_failed` und `payment.cancellation_failed`, im Webhook erst nach dem Commit ([MONITORING.md](../system-settings/MONITORING.md)). Rollt der Webhook die Zahlung zurück, entfernt `InvoiceService::afterTransaction()` die Dateien der zurückgerollten Rechnung.
- `CMS\Services\FeatureHooks\InvoiceHooks`: Hooks aus Bereich 5a, Routen, Menüpunkt, Sperrvermerk, Aufbewahrungsregel.
- Tabellen `cms_invoice_sequences` (`sequence_key`, `next_number`, `updated_at`) und `cms_invoices` (Nummer, Kreis, laufende Nummer, Typ, Bestellung, Konto, Storno-Verweis, Datum, Leistungszeitraum, Beträge, Steuermodus, Snapshot, PDF-Pfad, SHA-256, Ersteller, Sperrvermerk; seit 4.6.0 Format, Regelstand, Pfad und SHA-256 der E-Rechnung).
- Hook `cms_invoice_created(int $invoiceId, string $type, int $orderId, int $userId)` nach dem Erstellen (`type` = `invoice` | `cancellation`).
- Seiten: `CMS/admin/invoices.php` → `CMS/admin/views/subscriptions/invoices.php`, `CMS/member/invoices.php`.
- Nicht enthalten: Empfang von E-Rechnungen, Peppol, UBL und weitere ZUGFeRD-Profile.

### Verwandte Dokumente

[E-INVOICES.md](E-INVOICES.md) · [ORDERS.md](ORDERS.md) · [SUBSCRIPTION-SYSTEM.md](SUBSCRIPTION-SYSTEM.md) · [../legal/LEGAL.md](../legal/LEGAL.md) · [../legal/DATA-RETENTION.md](../legal/DATA-RETENTION.md) · [../../member/MEMBER-ROUTES.md](../../member/MEMBER-ROUTES.md) · [../../core/HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)
