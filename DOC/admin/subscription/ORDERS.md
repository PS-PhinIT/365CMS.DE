# 365CMS Projektdokumentation | Admin: Bestellungen & Zuweisung

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/orders` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_orders`

## English (summary)

Orders come from the public checkout `CMS/orders.php`, which the web server serves directly; since 4.3.6 it runs the regular bootstrap (session, security headers, helpers), the confirmation mail only uses letters, spaces, hyphens and apostrophes of the customer name (max. 60 characters) and goes to the same mailbox at most three times in 24 hours (case, quotes and `+` subaddresses do not count as a new address). Maintenance mode applies to the checkout too (HTTP 503 for visitors). Orders and manual subscription assignment are handled at `/admin/orders` (`CMS/admin/orders.php` → `CMS/admin/modules/subscriptions/OrdersModule.php` → `CMS/admin/views/subscriptions/orders.php`). Orders are stored in `cms_orders`, assignments in `cms_user_subscriptions`.

- Status filter: `pending`, `paid`, `cancelled`, `refunded`, `failed` (aliases `confirmed`/`completed` → `paid`).
- Actions: `assign_subscription` (user, plan, cycle `monthly|yearly|lifetime`), `update_status`, `delete`. Since 4.3.3 a manual change to `paid` records `paid_at` once.
- Since 4.6.0, with e-invoicing switched on, the checkout asks "I am ordering as" (business or private individual). Businesses must enter their company; VAT ID, invoice reference and, if offered, XRechnung are optional. The values are stored in `contact_data` and do not change price or tax. Switched off (default), the checkout is unchanged.
- CSV export: `?export=orders` or `?export=usage` (respects the status filter).
- Since 4.3.6 the order list is paged on the server (`?page=`, `?per_page=50|100|200`); before, only the newest 200 orders were shown. Since 4.4.6 the assignments are paged too (`?assignments_page=`), the assignment dialog can search all accounts and the CSV export has no row limit.

## Deutsch

### Herkunft der Bestellungen

Bestellungen entstehen im öffentlichen Checkout `CMS/orders.php` (Aufruf `/orders.php?plan=<id>&billing=monthly|yearly`; andere Werte gelten als `monthly`, `lifetime` wird nur im Adminbereich zugewiesen). Der Webserver liefert die Datei direkt aus, nicht über `index.php`. Seit 4.3.6 startet sie deshalb selbst den Bootstrap im Modus `web` (`CMS\Bootstrap::instance()`): Sitzung, Sicherheits-Header und CSP aus `Security::init()`, Anmeldung, Plugins, Theme und die globalen Hilfsfunktionen. Die `style`-Attribute der Kassenseite überführt wie bei allen Seiten der `InlineStyleRewriter` in nonce-geschützte Klassen. Die Sitzungsbereinigung (Garbage Collection) läuft auf der Kassenseite nicht; sie bleibt `index.php` überlassen, das die eingestellte Sitzungsdauer kennt. Der Wartungsmodus (`maintenance_mode`) gilt auch hier: Direkt nach dem Bootstrap prüft `CMS\Router::maintenanceResponseFor('/order')` mit derselben Regel wie der Router; Besucher erhalten vor jeder Bestelllogik die Wartungsseite mit HTTP 503 (`Retry-After`, `Cache-Control: no-store`), weder Formular noch Absenden legt eine Bestellung an, Admins können weiter bestellen. Bis 4.3.5 fehlte der Bootstrap (Audit 4.3.6 RACE-01): Das CSRF-Token ließ sich ohne Sitzung nie prüfen, niemand konnte bestellen, und das Standard-Theme brach mit einem Fatal Error ab (`esc_html()` undefiniert). Der Checkout

1. ist nur erreichbar, wenn die Core-Module `subscriptions` und `subscription_ordering` aktiv sind (sonst Weiterleitung auf `/`),
2. lädt ausschließlich aktive Pakete,
3. berechnet Netto/Steuer/Brutto aus `tax_rate` und `tax_included`; bei „Kleinunternehmer“ unter *Abos → Rechnungen* ohne Mehrwertsteuer und mit dem Hinweis auf § 19 UStG (seit 4.4.6),
4. verlinkt AGB- und Widerrufsseite aus den Paketeinstellungen,
5. prüft das CSRF-Token `checkout_process`,
6. verlangt Nachname, Straße, PLZ, Ort und E-Mail-Adresse (PLZ und Ort seit 4.4.6 auch auf dem Server; eine Rechnung über 250 € braucht sie),
7. begrenzt Bestellungen auf fünf je IP-Adresse und Stunde (`login_attempts`, Aktion `checkout_order`),
8. fügt die Bestellung mit Status `pending` zunächst unter einer eindeutigen vorläufigen `order_number` ein und ersetzt sie anschließend anhand der echten Zeilen-ID durch die endgültige Nummer,
9. reiht eine Bestätigung an die eingegebene E-Mail-Adresse und eine Kopie an `ADMIN_EMAIL` in die Mail-Warteschlange ein (`cms_mail()`).

### Angaben für die E-Rechnung (seit 4.6.0)

Ist die E-Rechnung unter *Abos → Rechnungen* eingeschaltet, fragt der Checkout „Ich bestelle als“ mit „Unternehmen“ und „Privatperson“. Ausgeschaltet (Vorgabe) oder ohne das Datenbank-Update bleiben Formular und gespeicherte Bestellung wie in 4.5.4.

| Feld | Regel | `contact_data` |
|---|---|---|
| Ich bestelle als | Pflicht, nichts ist vorgewählt | `customer_type`: `business` oder `private` |
| Firma | Pflicht bei Unternehmen | `company`, dazu die Spalte `company` |
| USt-IdNr. | freiwillig; Leerzeichen, Punkte und Striche entfallen, Muster je Land (EU, Nordirland, Schweiz). Ob es die Nummer gibt, wird nicht abgefragt | `vat_id` |
| Referenz für Ihre Rechnung | freiwillig, höchstens 100 Zeichen; Behörden tragen die Leitweg-ID ein | `buyer_reference` |
| Ich brauche die Rechnung als XRechnung | nur wenn XRechnung auf Wunsch erlaubt ist, nur mit Adresse in Deutschland; die Referenz ist dann Pflicht | `einvoice_format`: `xrechnung` oder leer |

- Bei Privatpersonen werden Firma, USt-IdNr., Referenz und Format nicht gespeichert, auch wenn sie mitgeschickt werden.
- Preis und Steuer der Bestellung hängen nicht von diesen Angaben ab. Zur USt-IdNr. und dem Steuermodus der Rechnung siehe [INVOICES.md](INVOICES.md).
- Kleinunternehmer mit der Einstellung „Für Geschäftskunden in Deutschland“ stellen einfache PDF aus; der Checkout bietet XRechnung dann nicht an.
- Fehler stehen am Feld und sind mit ihm verbunden (`aria-describedby`), die Eingaben bleiben stehen. Ohne JavaScript sind alle Felder sichtbar; geprüft wird immer auf dem Server.
- Die neuen Texte stehen in den Sprachdateien (`checkout.einvoice.*`) und folgen der Sprache der Website.
- Verlängerungen übernehmen `contact_data`. Bestellungen ohne `customer_type`, auch solche von Plugins, zählen mit Firma als Unternehmen, sonst als Privatperson (`EInvoiceCustomer::forOrder()`, `type_source` ist dann `derived`).

### Bestellbestätigung

Die Empfängeradresse der Bestätigung ist frei eingegeben und nicht bestätigt. Seit 4.3.6 (Audit 4.3.6 ACCESS-07) gilt deshalb:

- **Name in der Anrede:** `cms_checkout_mail_name()` übernimmt aus Vor- und Nachname nur Buchstaben (auch Umlaute und Akzente), Leerzeichen, Bindestrich und Apostroph und kürzt auf 60 Zeichen. Ziffern, Satzzeichen, Adressen und Links fallen weg; ohne Buchstaben lautet die Anrede „Guten Tag,“. Damit Buchstaben, die wie Satzzeichen aussehen, keinen Domainnamen nachbilden, wird der Name zuerst nach NFKC normalisiert (z. B. „․“ → „.“, Vollbreite → ASCII); Modifikatorbuchstaben wie „ꓸ“ oder „ˑ“ fallen weg (die Apostrophe „ʻ“ und „ʼ“ werden zu „’“), ein Wort, das Zeichen mehrerer Schriften mischt (z. B. lateinische Buchstaben mit „ᐟ“ oder einem kyrillischen „а“), fällt ganz weg, und auf einen Buchstaben folgen höchstens drei kombinierende Zeichen. Der übrige Mailtext ist fest. In der Bestellung selbst bleibt der Name wie eingegeben.
- **Grenze je Empfänger:** höchstens drei Bestätigungen je Adresse in 24 Stunden, über alle IP-Adressen und Sitzungen (`cms_checkout_claim_confirmation()`, `login_attempts` mit Aktion `checkout_confirm`). Gezählt wird je Postfach (`Security::mailboxIdentifier()`): Groß-/Kleinschreibung, Anführungszeichen um den lokalen Teil (`"name"@…`) und eine Subadresse (`name+text@…`) spielen keine Rolle, bei `gmail.com` und `googlemail.com` auch Punkte im lokalen Teil nicht. Versendet wird an die Adresse wie eingegeben. Darüber wird die Bestellung trotzdem angenommen; die Erfolgsseite meldet dann, dass die Bestätigung gerade nicht versendet werden konnte, und nennt die Bestellnummer. Die Kopie an `ADMIN_EMAIL` geht immer.

So lässt sich der Checkout nicht mehr nutzen, um im Namen der Website beliebige Texte an fremde Adressen zu schicken.

Checkout-Felder werden mit `cms_checkout_post_string(string $key, int $maxLength = 190)` aus `$_POST` gelesen. Der Helfer akzeptiert nur Zeichenketten; Arrays oder andere Typen werden zu `''`, Steuerzeichen entfernt, Außenraum getrimmt und die Ausgabe auf die jeweilige Feldgrenze gekürzt. Dadurch führen manipulierte Arrays wie `first_name[]=x` zu einer Validierungsablehnung statt zu einem `TypeError`.

### Testphase (seit 4.6.2)

Bietet das Paket Testtage an, steht über dem Bestellformular „Kostenlos testen“ mit dem Enddatum. Das Formular hat ein eigenes CSRF-Token (`checkout_trial`) und schickt `action=start_trial`; es legt keine Bestellung an und zählt nicht zur Grenze je IP-Adresse. Gäste sehen den Link zur Anmeldung. Regeln: [PACKAGES.md](PACKAGES.md#testphase-seit-462).

> Die Router-Route `GET|POST /order` (`PublicRouter::renderOrder()`/`handleOrder()`) bindet eine optionale `CMS/member/order_public.php` ein. Fehlt sie (Standard), leitet `/order` seit 3.4.12 auf `/orders.php` weiter (GET 302, POST 307, Query-String bleibt erhalten). Vorher lieferte die Route 404.

### Erzeugung der Bestellnummer

`PaymentService::provisionalOrderNumber()` liefert `TMP-` plus 32 zufällige Hex-Zeichen (insgesamt 36 Zeichen). Der Checkout benutzt diese Nummer nur für den INSERT. Dadurch hängt die Nummer nicht vom möglichen und unter MySQL veraltet zwischengespeicherten `AUTO_INCREMENT`-Wert aus `information_schema` ab; parallele Bestellungen erhalten bereits in der eindeutigen Spalte unterschiedliche Werte.

Nach dem INSERT erzeugt `PaymentService::formatOrderNumber($format, $orderId, $timestamp)` die endgültige Nummer mit der tatsächlich zurückgegebenen ID. Das gespeicherte Format `setting_order_number_format` fällt bei leerem Wert auf `BST{Y}{M}-{ID}` zurück. Unterstützte Platzhalter:

| Platzhalter | Wert |
|---|---|
| `{Y}` | Jahr mit vier Ziffern aus `$timestamp` |
| `{M}` | Monat mit zwei Ziffern |
| `{D}` | Tag mit zwei Ziffern |
| `{ID}` | echte ID, mindestens vierstellig links mit `0` aufgefüllt; längere IDs bleiben vollständig |
| `{R}` | vier großgeschriebene Hex-Zeichen aus zwei Zufallsbytes |

Fehlt `{ID}`, hängt die Methode `-{ID}` an, damit verschiedene Bestellungen eindeutig bleiben. Zulässig sind am Anfang ein ASCII-Buchstabe oder eine Ziffer und danach höchstens 55 Buchstaben, Ziffern, `-`, `_`, `.` oder `/`. Leeres bzw. ungültiges oder zu langes Format fällt auf `BST{Y}{M}-{ID}` zurück; die Spalte erlaubt 64 Zeichen und Verlängerungen reservieren Platz für `-Vxxxxxx`. `{Y}`, `{M}` und `{D}` werden mit der PHP-Ortszeitzone (`date()`) ausgewertet.

Schlägt nur das nachträgliche Setzen der endgültigen Nummer fehl, bleibt die Bestellung gültig mit dem `TMP-…`-Wert; der Fehler wird mit Kanal `orders.checkout` protokolliert. Folgebestellungen von Online-Verlängerungen ersetzen eine vorhandene Endung `-Vxxxxxx`, hängen stattdessen `-V` plus sechs Zeichen des Ereignis-Hashes an und umgehen `TMP` nicht durch eine Zahlenprognose.

### Oberfläche

- **Kennzahlen:** Umsätze, offene/bezahlte Bestellungen, aktive Abos, Ressourcen-Nutzung (Experten, Unternehmen, Events, Speaker, Speicher).
- **Filter:** `?status=pending|paid|cancelled|refunded|failed`.
- **Bestellliste:** Bestellnummer, Kunde, Paket, Zyklus, Betrag, Status, Datum. Seit 4.3.6 blättert die Liste auf dem Server: 50 Bestellungen je Seite (`?per_page=100` oder `200` wählbar), Seitenleiste mit Gesamtzahl unter der Tabelle, `?page=<n>`, der Statusfilter bleibt beim Blättern erhalten. Sortiert wird nach Bestelldatum, bei gleichem Zeitpunkt nach ID. Bis 4.3.5 zeigte die Liste fest die neuesten 200 Bestellungen; ältere waren dort nicht erreichbar. Das Aktionssymbol je Zeile kommt aus einem SVG-Sprite der Seite. Die Historie unten bezieht sich auf die Bestellungen der angezeigten Seite.
- **Manuelle Zuweisung:** Benutzer + Paket + Abrechnungszyklus → aktives Abo ohne Bestellung (z. B. für Partner, Tests, Kulanz). Die Auswahl zeigt höchstens 500 Konten; gibt es mehr, steht darüber ein Suchfeld, das alle Konten nach Benutzername, Anzeigename und E-Mail-Adresse durchsucht (seit 4.4.6, `GET /admin/orders?users=1&q=…`, JSON, höchstens 50 Treffer).
- **Zuweisungen:** 50 je Seite, neueste zuerst, `?assignments_page=<n>` (seit 4.4.6; vorher fest die neuesten 150). Filter und Seite beider Listen bleiben nach einer Aktion erhalten.

### Aktionen

| `action` | Parameter | Wirkung |
|---|---|---|
| `assign_subscription` | `user_id`, `plan_id`, `billing_cycle` (`monthly`, `yearly`, `lifetime`) | `SubscriptionManager::assignSubscription()`: setzt ein bestehendes aktives Abo, seit 4.6.2 auch eine Testphase und ein pausiertes Abo, auf `cancelled` und legt ein neues aktives Abo an |
| `update_status` | `id`, `status` | Bestellstatus ändern. Seit 4.3.3 hält ein manuelles „bezahlt“ (etwa nach Überweisung) einmalig die Zahlungszeit `paid_at` fest (Ortszeit); ein bereits gesetztes `paid_at` bleibt. Fehlt es bei einer älteren bezahlten Bestellung, trägt der Wechsel weg von „bezahlt“ das Bestelldatum ein (seit 4.4.6). Erstattungen und die Vorlage für Folgebestellungen ordnen nach dieser Zeit (siehe [PAYMENTS.md](PAYMENTS.md)). „Erstattet“ und „storniert“ ändern nur die Bestellung; seit 4.4.6 nennt die Meldung, was offen bleibt (Rechnung stornieren, Abo beenden, Betrag beim Anbieter erstatten). Meldet der Anbieter danach die Erstattung, holt das CMS Stornorechnung und Abo-Ende selbst nach |
| `delete` | `id` | Bestellung löschen; abgelehnt, solange eine gültige Rechnung dazu besteht (seit 4.4.4) oder der Checkout beim Anbieter noch bezahlt werden kann (seit 4.4.6): bis der Anbieter ihn als abgelaufen oder gescheitert meldet, längstens 14 Tage nach der Bestellung. Bis dahin stornieren statt löschen |
| `end_subscription` | `id` der Zuweisung | Abo sofort beenden, auch die wiederkehrende Zahlung beim Anbieter. Scheitert das dort, bleibt das Abo aktiv (seit 4.4.4). Seit 4.6.2 auch für Testphasen und pausierte Abos |
| `extend_trial` | `id` der Zuweisung, `days` (1 bis 365) | Laufende Testphase um so viele Tage verlängern (seit 4.6.2). Die Erinnerung kommt danach mit dem neuen Datum. Eintrag im Audit-Log: `subscription.trial.extended`. „Testphase beenden“ nutzt `end_subscription` |
| `pause_subscription` | `id` der Zuweisung | Abo pausieren (seit 4.6.2): kein Zugang über dieses Paket, die Laufzeit steht. Nicht bei Abbuchung durch den Zahlungsanbieter (die Zeile nennt den Grund), nicht für Testphasen und abgelaufene Abos. Audit-Log: `subscription.paused` |
| `resume_subscription` | `id` der Zuweisung | Pausiertes Abo fortsetzen (seit 4.6.2): Ende und Beginn verschieben sich um die Dauer der Pause. Audit-Log: `subscription.resumed` |

Seit 4.5.1 setzt `bulk` mehrere Bestellungen auf „Storniert“ oder „Fehlgeschlagen“ ([Mehrfachauswahl](../BULK-ACTIONS.md)). Bezahlte Bestellungen sind gesperrt, weil danach Schritte offen sein können. Zahlung, Erstattung und Löschen gehen nur einzeln.

### Export

`GET /admin/orders?export=orders[&status=…]` bzw. `?export=usage` streamt eine CSV-Datei (Bestellungen bzw. Ressourcen-Nutzung je Benutzer). Seit 4.4.6 gibt es keine Obergrenze mehr (vorher 5.000 Zeilen): Der Export liest Blöcke von 1.000 Zeilen und gibt sie sofort aus, Bestellungen nach ID absteigend. Fehler werden protokolliert (`orders.export_failed`). Bricht der Export mitten in der Datei ab, endet sie mit der Zeile „EXPORT UNVOLLSTÄNDIG“.

### Nie bezahlte Bestellungen

Stornierte, fehlgeschlagene und abgebrochene Bestellungen enthalten Name und Anschrift, obwohl keine Aufbewahrungspflicht besteht. Seit 4.4.6 löscht `CMS\Services\Payments\UnpaidOrders` sie

- bei einem ausgeführten Löschantrag und beim endgültigen Löschen eines Kontos ([DELETION-REQUESTS.md](../legal/DELETION-REQUESTS.md)): ohne begonnene Online-Zahlung sofort, sonst ab 14 Tagen,
- nach der Frist der Aufbewahrungsregel `orders.unpaid`: ab Werk aus, einstellbar unter *Abos → Pakete* (*Nie bezahlte Bestellungen löschen*), mindestens 14 Tage seit der letzten Änderung.

Nie gelöscht werden Bestellungen mit Zahlung (auch solche ohne Zahlungszeit, die laut Audit-Log einmal „bezahlt“ waren), mit Rechnung (auch einer stornierten), offene Käufe auf Rechnung und solche mit einem ungeklärten Zahlungsereignis (etwa einer Zahlung nach Storno, deren Erstattung aussteht).

### Datenmodell `cms_orders`

`order_number`, `user_id`, `plan_id`, `customer_name`, `customer_email`, `amount`, `tax_amount`, `total_amount`, `currency` (Standard `EUR`), `status`, `payment_method`, `billing_cycle`, `payment_ref`, `notes`, `contact_data` (JSON), Adressfelder (`forename`, `lastname`, `company`, `email`, `phone`, `street`, `zip`, `city`, `country`), Zeitstempel (`paid_at` = Zahlungszeit, `created_at`, `updated_at`).

### Verwandte Dokumente

[PACKAGES.md](PACKAGES.md) · [SUBSCRIPTION-SYSTEM.md](SUBSCRIPTION-SYSTEM.md) · [../../member/MEMBER-ROUTES.md](../../member/MEMBER-ROUTES.md)
