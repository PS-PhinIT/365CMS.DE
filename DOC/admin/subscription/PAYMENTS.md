# 365CMS Projektdokumentation | Admin: Zahlungen

> **Stand:** 2027-01-02 | **Version:** 4.5.4 | **Status:** Stable
> **Route:** `/admin/payments` | **Capability:** `payments.manage` | **CSRF-Aktion:** `admin_payments`

## English (summary)

Online payments for the checkout (`orders.php`) through **Stripe** (Checkout Session) and **Mollie** (hosted payment page; PayPal runs through Mollie). No card data reaches the server (PCI-DSS SAQ A). Orders become *paid* only through a verified provider webhook (`POST /payments/webhook/{stripe|mollie}`): Stripe signatures are checked (HMAC-SHA256 over `t.payload`, 300 s tolerance, several `v1`), Mollie payments are fetched from the API with the own key. Every provider event is processed once (`cms_payment_events`, unique per provider and event id). Amount and currency always come from the own order; a mismatch leaves the order unpaid. Order states: pending → paid | failed | cancelled, failed → paid | cancelled, paid → refunded. Paid orders of logged-in customers activate the plan; with *automatic renewal* Stripe/Mollie subscriptions are created and renewals extend `current_period_end` and add a paid follow-up order. Keys are stored encrypted, separately for test and live. Since 4.3.4 at most four Mollie webhooks are processed at the same time (constant `CMS_PAYMENT_WEBHOOK_SLOTS`, 0 = no limit); further calls get `503` with `Retry-After: 60` without contacting Mollie, and Mollie retries. The lookup at Mollie during a webhook waits at most 8 s instead of 20 s, and an unreachable API (or 429/5xx) yields `503` instead of `400`. Provider error texts stored with events are masked (credentials, tokens, e-mail and IP addresses as `[entfernt]`, no control characters). Service: `CMS\Services\Payments\PaymentService`.

## Deutsch

### Einrichten

1. *Abos → Zahlungen* öffnen, **Testmodus** eingeschaltet lassen.
2. **Stripe:** Secret Key (`sk_test_…` bzw. eingeschränkter Schlüssel `rk_test_…`) eintragen. Ein eingeschränkter Schlüssel braucht seit 4.4.6 auch Leserechte für PaymentIntents und Invoices, damit Erstattungen von Abo-Zahlungen zugeordnet werden. Im Stripe-Dashboard unter *Einstellungen → Webhooks* die angezeigte Webhook-URL mit den aufgeführten Ereignissen anlegen und das Signatur-Geheimnis (`whsec_…`) übernehmen.
3. **Mollie:** API-Key (`test_…`) eintragen. Die Webhook-URL wird bei jeder Zahlung mitgegeben.
4. Unter *Abos → Pakete* bei „Zahlungsmethoden“ Stripe, Mollie, PayPal (über Mollie) oder „Alle“ wählen. Nicht eingerichtete Anbieter blendet der Checkout aus; „Rechnung“ bleibt immer möglich.
5. Testkauf durchführen, unter „Letzte Anbieter-Ereignisse“ prüfen, dann Live-Schlüssel eintragen und den Testmodus ausschalten. Testkäufe erzeugen keine automatische Rechnung, damit der Rechnungsnummernkreis frei von Testbelegen bleibt.

Leere Schlüsselfelder behalten den gespeicherten Wert. Formate werden geprüft, damit Test- und Live-Schlüssel nicht vertauscht werden. Seit 4.3.0 lehnt das Speichern dasselbe Stripe-Webhook-Geheimnis für Test und Live ab: Im Stripe-Dashboard je Modus einen eigenen Webhook anlegen. Ein eingeschalteter Anbieter ohne vollständige Schlüssel im aktuellen Modus wird nicht gespeichert.

### Ablauf

| Schritt | Was passiert |
|---|---|
| Kunde bestellt mit Online-Zahlart | Bestellung `pending`, Checkout beim Anbieter (Betrag aus der Bestellung), Weiterleitung |
| Rücksprung `/payments/return/{Bestellnummer}?sig=…` | Signierter Link; zeigt nur den Stand („wird bestätigt“ aktualisiert sich alle 5 s) |
| Webhook des Anbieters | Prüfen, einmalig aufnehmen, Bestellung `paid` (Zeit `paid_at`), Abo zuweisen, Ereignis `cms_payment_succeeded` |
| Abo-Verlängerung | Periodenende verschieben, bezahlte Folgebestellung (`…-V…`), Ereignis `cms_subscription_renewed` |
| Zahlung fehlgeschlagen / abgebrochen | `failed` bzw. `cancelled`, Ereignis `cms_payment_failed` |
| Abo beim Anbieter beendet | `user_subscriptions.status = cancelled`, Ereignis `cms_subscription_ended` |

Gastbestellungen (ohne Konto) werden bezahlt, aber keinem Konto zugewiesen. Automatische Verlängerung gibt es nur für angemeldete Kunden.

### Sicherheit

- Webhook-Route ohne Sitzung und CSRF, aber mit Signatur bzw. Abruf beim Anbieter, Rate-Limit (300/min je IP), Körper höchstens 64 KB; auch im Wartungsmodus erreichbar.
- **Verifizierung:** Stripe über die Signatur `Stripe-Signature` (HMAC-SHA256, 300 s Zeitfenster, mehrere `v1`-Werte erlaubt); Mollie liefert nur eine Zahlungs-ID, deren Stand das CMS selbst beim Anbieter abruft.
- **Gleichzeitige Mollie-Webhooks (seit 4.3.4):** Weil jeder Mollie-Webhook bei Mollie nachfragt (auch einer mit erfundener ID), hielt eine langsame oder nicht erreichbare Mollie-API bis 4.3.3 je Aufruf einen PHP-Worker bis zu 20 s; wenige gleichzeitige Aufrufe konnten so alle Worker belegen. Seit 4.3.4 belegt ein Mollie-Webhook einen von höchstens vier Plätzen (Sperren `payment-webhook-1` … `-4` im Sperrverzeichnis, wie bei Cron und Sicherung). Ist kein Platz frei, antwortet die Route sofort `503 Später erneut.` mit `Retry-After: 60`, ohne bei Mollie nachzufragen; Mollie wiederholt jede Antwort außer 2xx (laut Mollie bis zu zehnmal über etwa 26 Stunden). Der Abruf bei Mollie wartet im Webhook höchstens 8 s (Verbindungsaufbau 4 s) statt 20 s; Checkout und Abo-Anlage behalten 20 s. Ist die Mollie-API nicht erreichbar oder meldet sie 429 bzw. 5xx, lautet die Antwort `503` statt `400`; eine unbekannte Zahlungs-ID bleibt `400`. Stripe prüft nur die Signatur und ist nicht begrenzt. **Stellschraube:** `define('CMS_PAYMENT_WEBHOOK_SLOTS', 8);` in `config/app.php` (ganze Zahl 0 bis 32, Standard 4; `0` schaltet die Begrenzung ab, etwa wenn das Sperrverzeichnis auf NFS liegt). Ein zu kleiner Wert verzögert Zahlungsbestätigungen bei Lastspitzen, weil Mollie erst nach einer Pause wiederholt. Ist das Sperrverzeichnis nicht nutzbar, wird ohne Begrenzung verarbeitet (Warnung im Log-Kanal `payments`).
- **Fehlertexte (seit 4.3.4):** Fehlertexte der Anbieter an Ereignissen („Letzte Anbieter-Ereignisse“, `payment_events.error`) werden mit `Ops\Redactor::foreignText()` bereinigt: Zugangsdaten, Token, E-Mail- und IP-Adressen erscheinen als `[entfernt]`, Steuerzeichen als Leerzeichen, höchstens 500 Zeichen.
- **Test und Live getrennt (seit 4.3.0):** Ein Stripe-Ereignis muss `livemode` passend zum Modus tragen. Im Testmodus wird ein Live-Ereignis abgelehnt, im Live-Modus ein Test-Ereignis, ein Ereignis ohne `livemode` (oder mit Text statt Wahrheitswert) immer; Antwort 400, nichts wird verbucht oder gespeichert. Das gilt auch, wenn die Signatur stimmt, etwa bei vertauschten Geheimnissen.
- **Idempotenz:** Jedes Ereignis wird genau einmal verarbeitet: `cms_payment_events` ist eindeutig je (`provider`, `provider_event_id`); wiederholte Zustellungen ändern nichts. Als verarbeitet gilt es seit 4.4.6 erst mit seinem Endstatus, der zusammen mit der Buchung gespeichert wird: Steht es noch auf „Empfangen“ (Verarbeitung läuft oder der PHP-Prozess brach ab), lautet die Antwort `503`, und eine Zustellung nach mehr als fünf Minuten übernimmt es. Lässt sich das Ereignis gar nicht speichern, lautet die Antwort `500`. Der Zustandsautomat der Bestellung kennt keine Rücksprünge (`paid` wird nie wieder `pending`).
- Beträge und Währung nie aus dem Request; Abweichung → Ereignis `failed`, Bestellung bleibt offen.
- Schlüssel verschlüsselt (`SettingsService`), getrennt für Test und Live; die Seite zeigt nur „gesetzt“.
- **Zustandswechsel (seit 4.2.8):** `failed`, `cancelled` und `refunded` werden wie `paid` per bedingtem `UPDATE` gesetzt; gleichzeitige Anbieter-Ereignisse setzen eine bezahlte Bestellung nicht zurück und verbuchen eine Erstattung nicht doppelt.
- **Zahlung nach Storno (seit 4.3.0):** Meldet der Anbieter eine Zahlung für eine stornierte Bestellung (etwa eine verspätete Zahlung nach abgelaufenem Checkout), bleibt die Bestellung storniert und es wird nichts freigeschaltet. Das Ereignis steht unter „Letzte Anbieter-Ereignisse“ als fehlgeschlagen mit dem Hinweis „Zahlung nach Storno“, und der Alarm `payment.after_cancel:<bestellung>` (Warnung) erscheint als Admin-Hinweis, per Webhook und, je nach Mindestschwere, per Mail. Den Betrag im Dashboard des Anbieters erstatten und den Alarm unter *Website-Zustand → Alarme* bestätigen; das Bestätigen entwarnt ihn. Vor dem Datenbank-Update auf v28 gibt es nur den Log-Eintrag im Kanal `payments`.
- **Abo nach Storno (seit 4.3.1):** Gehört zur Zahlung nach Storno ein Abo beim Anbieter (Stripe legt es mit dem Abo-Checkout an), wird es nach dem Speichern des Ereignisses sofort beendet, damit keine weitere Periode abgebucht wird. Der Alarm `payment.after_cancel:<bestellung>` nennt die Abo-ID und ob das Beenden geklappt hat; schlägt es fehl, das Abo im Dashboard des Anbieters von Hand beenden. Gehört die Abo-ID inzwischen zu einem aktiven Abo hier, bleibt sie bestehen.
- **Verlängerung ohne Abo (seit 4.3.1):** Bucht der Anbieter eine Verlängerung für ein Abo ab, das hier unbekannt oder gekündigt ist, bleibt das Ereignis wie bisher fehlgeschlagen und zusätzlich erscheint der Alarm `payment.unexpected_renewal:<abo>` (Warnung). Das Abo beim Anbieter beenden, die Zahlung erstatten und den Alarm bestätigen; das Bestätigen entwarnt ihn.
- **Interne Fehler:** Die Verarbeitung wird zurückgerollt und mit 500 beantwortet, damit der Anbieter wiederholt. Scheitert danach auch das Entfernen des Ereignisses, wird der Fall seit 4.2.15 als kritisch protokolliert (auch im Audit-Log); erst eine Wiederholung nach mehr als fünf Minuten verarbeitet es dann (seit 4.4.6, vorher wurde sie verworfen). Kommt keine mehr, die Bestellung von Hand prüfen.
- Webhooks nach außen (`order.paid`, `order.failed`, `subscription.renewed`) enthalten nur IDs.

### Grenzen

Erstattungen werden im Dashboard des Anbieters ausgelöst. Seit 4.1.7 verarbeitet das CMS die Rückmeldung: Eine vollständige Erstattung oder Rückbuchung (Stripe `charge.refunded`, `charge.dispute.created`; Mollie `amountRefunded`/`amountChargedBack`) setzt die Bestellung auf `refunded`, erzeugt die Stornorechnung und beendet das zugehörige Abo, auch beim Anbieter. Teilerstattungen ändern den Status nicht. Bei Stripe die beiden Ereignisse im Webhook ergänzen.

**Abo-Zahlungen bei Stripe (seit 4.4.6):** Die Bestellung kennt die Rechnung (`in_…`), Erstattung und Rückbuchung nennen die Zahlung (`pi_…`). Nennt das Ereignis die Rechnung nicht, schlägt das CMS sie bei Stripe nach (höchstens 8 s je Abruf; ist Stripe nicht erreichbar, Antwort `500` und Wiederholung). Fehlt zu einem hier geführten Abo die Bestellung oder darf der Schlüssel nicht lesen, erscheint der Alarm `payment.refund_unmatched`. Zahlungen anderer Shops am selben Stripe-Konto lösen keinen Alarm aus.

**Von Hand erstattet oder storniert (seit 4.4.6):** Kommt die Erstattung für eine bezahlte Bestellung, die in der Verwaltung schon auf `refunded` oder `cancelled` steht, bleibt der Status; Stornorechnung und Ende des Abos (auch beim Anbieter) werden nachgeholt. Ein inzwischen von Hand zugewiesenes Paket bleibt bestehen.

**Erstattung einer früheren Periode (seit 4.3.0):** Das Abo endet nur, wenn die erstattete Bestellung die aktuelle Periode bezahlt hat. Gibt es zu Konto und Paket eine später bezahlte Bestellung (Zeit `paid_at`, ohne sie `created_at`; bei gleicher Zeit die größere ID; seit 4.3.3, vorher entschied die ID), etwa eine Verlängerung oder eine zweite, später bezahlte Bestellung desselben Pakets, wird nur die erstattete Bestellung `refunded` (mit Stornorechnung und `cms_payment_refunded`); das Abo läuft weiter, und das Ereignis trägt den Hinweis „Erstattung einer früheren Periode“. Früher bezahlte Bestellungen sowie offene, erstattete oder fremde zählen nicht. Nach erfolgreicher Verarbeitung kommt `cms_subscription_ended` zuerst, danach `cms_payment_refunded($orderId, $provider, $event)`.

Kündigungen gehen seit 4.1.7 vom CMS an den Anbieter (Stripe: Abo löschen bzw. `cancel_at_period_end`, Mollie: Abo des Kunden löschen):
- **Tarifwechsel:** Beim Zuweisen eines neuen Pakets wird das wiederkehrende Abo des alten Pakets beim Anbieter beendet (keine Doppelabbuchung). Mollie führt Abos je Kunde, und jeder Abo-Checkout legt einen neuen an; seit 4.4.6 sucht das CMS deshalb über alle bezahlten Bestellungen des Kontos den richtigen Kunden. Scheitert das Beenden, läuft der Wechsel weiter und der Alarm `payment.recurring_open:<abo>` erscheint.
- **Kontolöschung (seit 4.4.6):** Vor dem endgültigen Löschen eines Kontos (Benutzerverwaltung, Löschantrag) werden seine Abos beim Anbieter beendet; Fehler melden der Alarm und die Meldung in der Verwaltung.
- **Abo beim Anbieter unbekannt (seit 4.4.6):** Kennt Mollie das Abo unter keinem Kunden des Kontos, gilt es hier als beendet, und `payment.recurring_open:<abo>` bittet um eine Prüfung im Dashboard.
- **Kündigung durch Mitglieder:** unter *Mitgliederbereich → Abo* mit Bestätigung. Das Abo bleibt bis zum Ende der bezahlten Periode (`end_date`) aktiv, danach endet der Zugang. Hook `cms_subscription_cancelled_by_member`.
- Schlägt der Aufruf beim Anbieter fehl, wird das protokolliert (Kanal `payments`) und das Mitglied erhält eine Fehlermeldung. Dann im Dashboard des Anbieters kündigen.

Bleibt die Verlängerung eines Abos mit wiederkehrender Zahlung beim Anbieter aus (verspäteter Webhook, Wiederholung der Abbuchung), behält das Mitglied den Zugang bis zu `grace_period_days` Tage über das Laufzeitende hinaus (Standard 3, siehe [PACKAGES.md](PACKAGES.md)); die Seite *Mitgliederbereich → Abo* zeigt „Nächste Verlängerung“ nur für solche Abos, sonst „Läuft bis“. Abos per Rechnung, gekündigte und erstattete Abos enden mit `end_date` (seit 4.1.9).

Verlängerungen und Anbieter-Abos (seit 4.1.9):
- **Mollie-Abo:** Es entsteht erst nach dem Abschluss der Datenbank-Transaktion der Erstzahlung. Bricht die Verarbeitung ab und der Anbieter wiederholt das Ereignis, entsteht dadurch kein zweites Abo.
- **Fehlgeschlagene Verlängerung:** `cms_payment_failed` nennt die letzte Bestellung des Abos (`order_id` im Webhook-Ereignis `order.failed`) statt 0.
- **Folgebestellung:** Vorlage ist die zuletzt bezahlte Bestellung beim selben Anbieter (nach `paid_at`, ohne sie `created_at`; bei gleicher Zeit die größere ID; seit 4.3.3), sonst die zuletzt bezahlte oder erstattete Bestellung des Pakets. Gibt es keine, bleibt die Verlängerung verbucht, es entsteht aber keine Folgebestellung und keine Rechnung; das steht im Log (Kanal `payments`), und der Hook `cms_subscription_renewal_unbilled` wird ausgelöst.

### Zeitzonen

Die Unix-Zeitstempel von Stripe/Mollie beschreiben instanztlose Zeitpunkte. `user_subscriptions.current_period_end` speichert das vom Anbieter bzw. aus dessen Ereignis ermittelte Periodenende unverändert als **UTC** (`gmdate()`). Dagegen liegen die vom übrigen Core mit `NOW()` verglichenen Spalten `orders.created_at`, `orders.paid_at`, `user_subscriptions.end_date`, `user_subscriptions.next_billing_date` und `user_subscriptions.cancelled_at` in der **PHP-/Datenbank-Ortszeit** (`date()`; die Datenbank-Sitzungszone wird an PHP angeglichen).

Dasselbe Ablaufdatum kann deshalb in `current_period_end` und in `end_date`/`next_billing_date` bei einer von UTC abweichenden Zone eine andere Uhrzeit zeigen; es bleibt derselbe Zeitpunkt. `payment_events` wird getrennt davon in UTC protokolliert. Provider-Ende wird nie vor dem Speichern in Ortszeit umgerechnet, und die Ortszeitspalten werden nicht mit UTC-Zeichenketten befüllt.

**Monatsletzter (seit 4.3.0):** Monats- und Jahresschritte bleiben am Monatsende (`BillingCycle`). Ein Monatsabo ab dem 31.01. endet am 28.02. (29.02. im Schaltjahr) statt am 03.03., ein Jahresabo ab dem 29.02. am 28.02. des Folgejahres. Gerechnet wird in der Zeitzone der Seite, gleich für das Periodenende ohne Angabe des Anbieters (`PaymentService::periodEnd()`), für den Leistungszeitraum der Rechnung und für `next_billing_date` beim Zuweisen eines Pakets. Liefert der Anbieter ein Periodenende, gilt dieses. Jeder Schritt geht vom vorigen Datum aus: Nach einem kurzen Monat bleibt der Tag kleiner (31.01. → 28.02. → 28.03.). Der Leistungszeitraum einer Rechnung endet am Kalendertag vor dem Folgetermin, auch wenn dazwischen die Sommerzeit beginnt oder endet (seit 4.3.2; vorher konnte er an diesen Tagen einen Tag zu kurz oder zu lang ausfallen).

Für die Anzeige rechnet die Mitgliederseite (*Abonnement*, Hinweis „Nächste Verlängerung“) `current_period_end` aus UTC in die PHP-Zeitzone um; nur ohne gültigen Wert greift sie auf `next_billing_date`/`end_date` zurück.

**Grenze beim Sommerzeitwechsel:** Die Datenbank-Sitzungszone ist ein fester Versatz (`date('P')`, z. B. `+01:00`), keine benannte Zone. Seit 4.2.10 setzt `Database` den Versatz neu, wenn sich `date('P')` während eines lang laufenden Prozesses (Cron, Warteschlange) ändert. `orders.created_at`/`updated_at` sind `TIMESTAMP`-Spalten und werden beim Lesen in den Versatz der lesenden Sitzung umgerechnet; `orders.paid_at` und die Datumsspalten von `user_subscriptions` sind `DATETIME` und behalten die Ortszeit zum Schreibzeitpunkt. Eine Bestellung aus der Winterzeit zeigt deshalb, im Sommer gelesen, `created_at` eine Stunde nach `paid_at`, obwohl beides derselbe Zeitpunkt war. Vergleiche mit `NOW()` innerhalb einer Sitzung bleiben korrekt; die einheitliche Behandlung (benannte Zone oder UTC für alle Spalten) ist für 4.3 vorgesehen.

PayPal direkt (ohne Mollie) ist nicht angebunden. Rechnungen: Bereich 5b.

### Technik

| Baustein | Datei |
|---|---|
| Dienst | `CMS/core/Services/Payments/PaymentService.php` |
| Gateways | `StripeGateway.php`, `MollieGateway.php`, `AbstractGateway.php`, `PaymentGatewayInterface.php` |
| Einstellungen | `PaymentSettings.php` (Gruppe `payments`) |
| Routen | `CMS/core/Routing/PaymentRouter.php` |
| Admin | `CMS/admin/payments.php`, `CMS/admin/views/subscriptions/payments.php` |
| Tabelle | `cms_payment_events`; Spalten `orders.provider`, `provider_checkout_id`, `paid_at`; `user_subscriptions.provider`, `provider_subscription_id`, `current_period_end` |
