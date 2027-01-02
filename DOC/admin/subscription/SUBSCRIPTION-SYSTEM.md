# 365CMS Projektdokumentation | Admin: Abo-System & Einstellungen

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/subscription-settings` (Alt-Route `/admin/subscriptions` leitet um) | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_sub_settings`

## English (summary)

The subscription system consists of `CMS\SubscriptionManager` (`CMS/core/SubscriptionManager.php`), the tables `cms_subscription_plans`, `cms_user_subscriptions`, `cms_subscription_usage`, `cms_orders`, group plans via `cms_user_groups.plan_id`, and a set of core modules (`subscriptions`, `subscription_limits`, `subscription_member_area`, `subscription_ordering`, `subscription_public_pricing`, plus the three admin page modules). The settings page `/admin/subscription-settings` (`SubscriptionSettingsModule`) stores the master switches and the default plan; those switches are the legacy settings behind the core modules.

Resolution order of a user's plan: active direct subscription → plan of an active group → free plan (active, both prices 0, slug `free` first). Without a free plan the account has no plan (since 4.4.6).

## Deutsch

### Bausteine

| Baustein | Datei / Tabelle |
|---|---|
| Laufzeit-API | `CMS/core/SubscriptionManager.php` |
| Pakete | `cms_subscription_plans` ([PACKAGES.md](PACKAGES.md)) |
| Abos der Benutzer | `cms_user_subscriptions` (`status`: `active`, `cancelled`, `expired`, `trial`, `suspended`; `billing_cycle`: `monthly`, `yearly`, `lifetime`; `start_date`, `end_date`, `next_billing_date`, `cancelled_at`, seit 4.6.2 `access_since` und `paused_at`) |
| Ressourcen-Nutzung | `cms_subscription_usage` |
| Gruppen-Pakete | `cms_user_groups.plan_id` ([../users-groups/GROUPS.md](../users-groups/GROUPS.md)) |
| Bestellungen | `cms_orders` ([ORDERS.md](ORDERS.md)) |
| Mitgliederansicht | `/member/subscription` (`CMS/member/subscription.php`) |
| Checkout | `CMS/orders.php` |

### Einstellungen auf `/admin/subscription-settings`

| Feld | Option | Standard | Wirkung |
|---|---|---|---|
| Limits & Zugriffsgates | `subscription_limits_enabled` | an | Plugin-Freigaben und Ressourcenlimits werden durchgesetzt |
| Member-Abo-Bereich | `subscription_member_area_enabled` | an | `/member/subscription` sichtbar |
| Bestellungen & Upgrades | `subscription_ordering_enabled` | an | Checkout `/orders.php` erlaubt |
| Öffentliche Preise | `subscription_public_pricing_enabled` | an | Paketübersicht für Besucher |
| Standardpaket | `subscription_default_plan_id` | 0 (keins) | Wird neuen Benutzern zugewiesen (`assignConfiguredDefaultPlan()`) |
| Beim Paketwechsel neu beginnen | `subscription_clock_restart_on_change` | aus | Seit 4.6.2: Jeder Wechsel in ein anderes Paket beginnt für Inhalte mit Wartezeit wieder bei Tag 0. Frühere Wechsel ändern sich nicht |
| Mitglieder täglich über neu freie Inhalte benachrichtigen | `member_contents_digest` | aus | Seit 4.6.2: höchstens eine Nachricht je Person und Tag, von Mitgliedern abbestellbar. E-Mails brauchen die Mail-Warteschlange und den Cron ([CONTENT-ACCESS.md](../../core/CONTENT-ACCESS.md#nachricht-über-neu-freie-inhalte-seit-462)) |
| Hinweis bei deaktivierter Aboverwaltung | `subscription_disabled_notice` | „Die Aboverwaltung ist derzeit deaktiviert. Es gelten aktuell keine Limits.“ | erscheint, wenn ein Mitglied bei abgeschalteter Aboverwaltung `/member/subscription` öffnet |

Diese Schalter sind die *Legacy-Settings* der gleichnamigen Core-Module. Der Modul-Manager (`/admin/modules`) zeigt denselben Zustand; ein Modul ist nur aktiv, wenn auch seine Abhängigkeit `subscriptions` aktiv ist.

### Core-Module der Aboverwaltung

| Modul | Label | Abhängigkeit | Legacy-Setting |
|---|---|---|---|
| `subscriptions` | Aboverwaltung Core | – | `subscription_enabled` |
| `subscription_admin_packages` | Pakete & Abo-Einstellungen (`/admin/packages`) | `subscriptions` | – |
| `subscription_admin_orders` | Bestellungen & Zuweisung (`/admin/orders`, `/admin/payments`, `/admin/invoices`) | `subscriptions` | – |
| `subscription_admin_settings` | Abo-Einstellungen (`/admin/subscription-settings`) | `subscriptions` | – |
| `subscription_limits` | Paketlimits & Zugriffsgates | `subscriptions` | `subscription_limits_enabled` |
| `subscription_member_area` | Member-Abo-Bereich | `subscriptions` | `subscription_member_area_enabled` |
| `subscription_ordering` | Bestell- & Upgrade-Prozesse | `subscriptions` | `subscription_ordering_enabled` |
| `subscription_public_pricing` | Öffentliche Paketkommunikation | `subscriptions` | `subscription_public_pricing_enabled` |

### Laufzeit-API (`SubscriptionManager::instance()`)

| Methode | Zweck |
|---|---|
| `getUserSubscription(int $userId)` | Aktives Paket ermitteln: direktes Abo (`active` oder seit 4.6.2 `trial`, `end_date` leer, in der Zukunft oder in der Kulanzzeit eines Anbieter-Abos; Vergleich in der PHP-/Datenbank-Ortszeit). Bei mehreren gilt bezahlt vor Testphase vor Preis 0; ein mindestens gleich teures Paket über eine Gruppe geht der Testphase vor → Paket einer aktiven Gruppe (teuerstes zuerst) → kostenloses Paket (aktiv, beide Preise 0; zuerst der Slug `free`, sonst nach Sortierung) → `null` |
| `isLimitEnforcementEnabled()` | Modul `subscription_limits` aktiv? |
| `canAccessPlugin($userId, $slug)` | Prüft `plugin_<slug>` des Pakets (z. B. `plugin_events`); ohne Limitdurchsetzung immer `true` |
| `checkLimit($userId, $resource)` | Liest `limit_<resource>` des Pakets (`experts`, `companies`, `events`, `speakers`, `storage_mb`) und vergleicht mit der aktuellen Nutzung: `-1` = unbegrenzt, `0` = gesperrt, sonst `Nutzung < Limit` |
| `getCurrentUsage()` / `updateUsage()` | Zähler in `cms_subscription_usage` lesen/schreiben |
| `assignSubscription($userId, $planId, $cycle)` | Neues aktives Abo, bisheriges wird `cancelled`, seit 4.6.2 auch eine Testphase und ein pausiertes Abo. Monats- und Jahresabos bleiben seit 4.3.0 am Monatsende (31.01. → 28.02. bzw. 29.02. statt 03.03.) |
| `pauseSubscription($id)`, `resumeSubscription($id)` | Abo pausieren und fortsetzen (4.6.2): In der Pause gibt es keinen Zugang, danach verschieben sich Beginn und Ende um ihre Dauer. Abos mit Abbuchung beim Anbieter und Testphasen lassen sich nicht pausieren; die Antwort nennt den Grund |
| `pausedSubscription($userId)` | Pausiertes Abo eines Kontos für die Anzeige, sonst `null` (4.6.2); nach `getUserSubscription()` ohne weitere Abfrage |
| `changeBegin($id, $date, $expected)` | Beginn der Mitgliedschaft auf einen Tag setzen (4.6.2), löst `cms_subscription_begin_changed` aus ([CONTENT-ACCESS.md](../../core/CONTENT-ACCESS.md#beginn-und-tage-seit-462)) |
| `CMS\Services\Access\TrialService` | Testphase ohne Zahlungsmittel (4.6.2): eigene Zeile mit `status` = `trial` und `end_date`, daneben läuft ein Gratispaket weiter. Beginn, Verlängern und Tageslauf stehen dort, nicht in `assignSubscription()` ([PACKAGES.md](PACKAGES.md#testphase-seit-462)) |
| `assignConfiguredDefaultPlan($userId)` | Standardpaket zuweisen |
| `getRenewalSettings()`, `getSubscriptionRenewalNotice()`, `getRenewalOverview()` | Verlängerungs- und Ablaufhinweise (Kulanzzeit, Erinnerung vor Ablauf) |
| `getAllPlans()`, `getPlan()`, `seedDefaultPlans()` | Paketverwaltung |

Plugins nutzen diese API, um Funktionen paketabhängig freizuschalten:

```php
$subs = \CMS\SubscriptionManager::instance();
if (!$subs->canAccessPlugin($userId, 'events') || !$subs->checkLimit($userId, 'events')) {
    // Upgrade-Hinweis anzeigen
}
```

### Hinweise

- Ist die Limitdurchsetzung aus, gelten keine Paketgrenzen: auch nicht für Free-Benutzer.
- Konten ohne Abo und ohne Gruppenpaket erhalten nur ein kostenloses Paket (`seed_defaults` legt „Free“ an). Gibt es keines, haben sie kein Paket: Plugin-Freigaben und Limits verweigern dann den Zugriff. Bis 4.4.5 galt ersatzweise das günstigste kostenpflichtige Paket. Sollen solche Konten bestimmte Leistungen haben, ein Paket zum Preis 0 anlegen oder unter *Standardpaket* eines für neue Konten festlegen.
- Zahlungen werden nicht aus dem Rücksprung, sondern erst nach einem verifizierten Anbieter-Webhook als bezahlt gebucht; siehe [PAYMENTS.md](PAYMENTS.md).
- Zeitspalten von Abo, Bestellung und Zahlung folgen bewusst zwei Darstellungen: `current_period_end` und das Ereignisprotokoll stehen in UTC; `start_date`, `end_date`, `next_billing_date`, `cancelled_at`, `created_at` und `paid_at` in PHP-/Datenbank-Ortszeit. `NOW()`-Vergleiche greifen daher auf die Ortszeitspalten zu. Details und die Abgrenzung der Provider-Zeit stehen in [PAYMENTS.md](PAYMENTS.md).

### Verwandte Dokumente

[README.md](README.md) · [PACKAGES.md](PACKAGES.md) · [ORDERS.md](ORDERS.md) · [../system-settings/README.md](../system-settings/README.md)
