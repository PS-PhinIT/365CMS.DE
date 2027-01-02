# 365CMS Projektdokumentation | Admin: Abo-Pakete

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/packages` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_packages`

## English (summary)

Subscription packages (plans) are managed at `/admin/packages` (`CMS/admin/packages.php` → `CMS/admin/modules/subscriptions/PackagesModule.php` → `CMS/admin/views/subscriptions/packages.php`). Plans live in `cms_subscription_plans`. Actions: `save`, `toggle`, `delete`, `seed_defaults`, `save_package_settings`. The same page also holds the billing/package settings (renewal, tax, legal pages, retention of unpaid orders) handled by `SubscriptionSettingsModule::savePackageSettings()`. Since 4.6.2 a paid plan can offer a trial without payment details (`trial_days`, 0 to 365, default 0): once per person, confirmed email address required, ends by itself at the end of its last day.

## Deutsch

### Paketliste

Die Seite zeigt alle Pakete mit Preisen, Limits, Status (aktiv/inaktiv), Hervorhebung („empfohlen“) und Sortierung.

| Aktion | Wirkung |
|---|---|
| `save` | Paket anlegen/ändern (Name Pflicht, Slug eindeutig) |
| `toggle` | Aktiv/inaktiv umschalten |
| `delete` | Paket löschen: **abgelehnt**, solange aktive Benutzer zugewiesen sind, Probe- oder pausierte Abos bestehen, Gruppen das Paket nutzen (beides seit 4.4.6, die Meldung nennt die Gruppen), es als Standardpaket für neue Mitglieder eingestellt ist (seit 4.4.6) oder Bestellungen dazu bestehen (seit 4.4.4; Paket dann deaktivieren); seit 4.6.1 auch, solange ein Download oder eine Zugriffsregel es verlangt |
| `seed_defaults` | Legt die sechs Standardpakete an bzw. ergänzt fehlende; „Professional“ wird als empfohlen markiert |
| `save_package_settings` | Abrechnungseinstellungen speichern (siehe unten) |

Seit 4.5.1 kannst Du mehrere Pakete auswählen und aktivieren oder deaktivieren ([Mehrfachauswahl](../BULK-ACTIONS.md)). Löschen geht nur einzeln.

### Standardpakete (`SubscriptionManager::seedDefaultPlans()`)

| Slug | Name | Monatlich | Jährlich |
|---|---|---|---|
| `free` | Free | 0,00 € | 0,00 € |
| `basic` | Basic | 9,99 € | 99,00 € |
| `professional` | Professional (empfohlen) | 29,99 € | 299,00 € |
| `business` | Business | 79,99 € | 799,00 € |
| `premium` | Premium | 149,99 € | 1 499,00 € |
| `enterprise` | Enterprise | 499,99 € | 4 999,00 € |

### Felder eines Pakets

| Feld | Spalte | Hinweis |
|---|---|---|
| Name, Slug, Beschreibung | `name`, `slug`, `description` | Slug: Kleinbuchstaben, Ziffern, Bindestrich |
| Preis monatlich / jährlich | `price_monthly`, `price_yearly` | Dezimal, Währung EUR. Beide 0 = kostenlos: Das Paket gilt dann für alle Konten ohne Abo ([SUBSCRIPTION-SYSTEM.md](SUBSCRIPTION-SYSTEM.md)). Ein leeres Preisfeld wird seit 4.4.6 abgewiesen |
| Testtage | `trial_days` | 0 bis 365, ab Werk 0 = keine Testphase; nur für Pakete mit Preis (seit 4.6.2, [Testphase](#testphase-seit-462)) |
| Limits | `limit_experts`, `limit_companies`, `limit_events`, `limit_speakers`, `limit_storage_mb` | `-1` = unbegrenzt, `0` = gesperrt; Standard Speicher 1000 MB. Ein geleertes Feld behält den bisherigen Wert (seit 4.4.6) |
| Plugin-Freigaben | `plugin_experts`, `plugin_companies`, `plugin_events`, `plugin_speakers` | Zugriff auf die jeweiligen Plugin-Bereiche |
| Feature-Flags | `feature_analytics`, `feature_advanced_search`, `feature_api_access`, `feature_custom_branding`, `feature_priority_support`, `feature_export_data`, `feature_integrations`, `feature_custom_domains` | Werden von Plugins/Theme über `SubscriptionManager` abgefragt |
| Aktiv, Sortierung, empfohlen | `is_active`, `sort_order`, Option „featured“ | Inaktive Pakete sind im Checkout nicht bestellbar |

### Testphase (seit 4.6.2)

Trägst Du bei einem Paket Testtage ein, können Mitglieder es ohne Zahlungsdaten testen. „Kostenlos testen“ steht im Mitgliederbereich unter *Abonnement* in der Liste der Pakete und auf `/order`, jeweils mit dem Tag, an dem die Testphase endet. Es entsteht keine Bestellung und keine Rechnung, und aus der Testphase wird nie von selbst ein bezahltes Abo.

- **Ende:** Die Testphase endet um 23:59:59 Uhr ihres letzten Tages. Der Zugang endet auch dann pünktlich, wenn der Cron steht. Danach gilt wieder, was vorher galt, etwa das Gratispaket oder das Paket einer Gruppe.
- **Einmal je Person:** Gezählt werden das Konto und das Postfach, auch nach dem Löschen des Kontos und bei anderer Schreibweise der Adresse. Voraussetzung ist eine bestätigte E-Mail-Adresse. Wer sich mit einem neuen Postfach anmeldet, kann noch einmal testen.
- **Nicht möglich** ist sie mit einem laufenden oder pausierten bezahlten Abo und für ein Paket, das das Konto schon hat oder hatte.
- **Erinnerung:** Drei Tage vor dem Ende geht eine Mail mit dem Datum und dem Link zu den Paketen hinaus, genau eine je Testphase. Stand der Cron still, kommt sie bis zum Ende nach. Dauert die Testphase höchstens drei Tage, kommt sie am Tag nach dem Beginn. Wer gekündigt hat, bekommt keine.
- **Kündigen:** Mitglieder können jederzeit kündigen und behalten den Zugang bis zum Ende.
- **Kauf:** Sobald eine Bestellung bezahlt ist oder Du ein Paket zuweist, ersetzt das neue Abo die Testphase. Eine offene Bestellung ändert nichts.
- **Verwaltung:** Verlängern und sofort beenden kannst Du unter *Abos → Bestellungen* ([ORDERS.md](ORDERS.md#aktionen)).
- **Testtage ändern:** Laufende Testphasen behalten ihr Ende. 0 beendet das Angebot, nicht die laufenden Testphasen.

Die Testphase braucht die Module `subscriptions` und `subscription_ordering`. Themes und Plugins mit eigener Paketübersicht rufen `cms_trial_offer($plan)` auf ([CONTENT-ACCESS.md](../../core/CONTENT-ACCESS.md#themes-und-plugins)). Datenschutz, Fristen und Alarme beschreibt [MEMBERSHIP.md](MEMBERSHIP.md).

### Abrechnungs- und Paketeinstellungen (`save_package_settings`)

| Feld | Option | Standard |
|---|---|---|
| Abos aktiv | `subscription_enabled` | `1` |
| Automatische Verlängerung | `auto_renewal` | an |
| Kulanzzeit nach Ablauf (Tage) | `grace_period_days` | 3 |
| Zahlungsarten | `payment_methods` | `invoice` (weitere: `stripe`, `mollie`, `paypal` über Mollie, `all`) |
| Steuersatz / inkl. MwSt. | `tax_rate`, `tax_included` | 19 % / ja. Gilt nicht, solange unter *Abos → Rechnungen* „Kleinunternehmer“ eingestellt ist (seit 4.4.6) |
| Erinnerung vor Ablauf (Tage) / E-Mail | `notification_before_expiry`, `notification_email` | 7 / leer |
| AGB-Seite / Widerrufsseite | `terms_page_id`, `cancellation_page_id` | keine (Seiten-ID aus `cms_pages`) |
| Nie bezahlte Bestellungen löschen (Tage) | `order_unpaid_retention_days` | 0 = nie, sonst mindestens 14 (seit 4.4.6, siehe [ORDERS.md](ORDERS.md#nie-bezahlte-bestellungen)) |
| Testphasen gelöschter Konten merken (Monate) | `membership_person_key_months` | 12, höchstens 60; 0 = sofort löschen (seit 4.6.2, siehe [MEMBERSHIP.md](MEMBERSHIP.md#daten-und-fristen)) |

> **Leere Zahlenfelder (seit 4.4.6):** Ein leeres oder nicht lesbares Zahlenfeld behält den bisherigen Wert, und die Meldung nennt das Feld. Vorher galt es als 0. Eine eingetragene 0 gilt weiterhin.
>
> **Entfernte Felder (4.4.6):** Testphase (die allgemeine Einstellung; seit 4.6.2 gibt es [Testtage je Paket](#testphase-seit-462)), Kündigungsfrist, Rechnungspräfix und nächste Rechnungsnummer hatten nie eine Wirkung und stehen nicht mehr im Formular. Gespeicherte Werte bleiben unberührt. Den Nummernkreis der Rechnungen stellst Du unter *Abos → Rechnungen* ein ([INVOICES.md](INVOICES.md#nummernkreis)).

> **Zahlungen:** Seit 4.1.0 bindet der Core **Stripe** und **Mollie** (PayPal läuft über Mollie) an, siehe [PAYMENTS.md](PAYMENTS.md). Bezahlt wird nur per verifiziertem Webhook. Bestellungen per Rechnung bleiben `pending`, bis sie in `/admin/orders` manuell auf `paid` gesetzt werden.
>
> **Kulanzzeit (`grace_period_days`, wirksam seit 4.1.9):** Sie gilt für Abos mit wiederkehrender Zahlung beim Anbieter, solange sie nicht gekündigt sind: Bleibt die Verlängerung aus (z. B. verspäteter Webhook oder Wiederholung der Abbuchung), behält das Mitglied den Zugang bis zu so viele Tage über das Laufzeitende hinaus, bis die Zahlung eingeht. Gekündigte, erstattete, per Rechnung bezahlte und manuell zugewiesene Abos enden mit ihrem Laufzeitende. Der Wert 0 schaltet die Kulanzzeit ab.

### Verwandte Dokumente

[ORDERS.md](ORDERS.md) · [SUBSCRIPTION-SYSTEM.md](SUBSCRIPTION-SYSTEM.md) · [../users-groups/GROUPS.md](../users-groups/GROUPS.md)
