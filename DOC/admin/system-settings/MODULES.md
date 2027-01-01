# 365CMS Projektdokumentation | Admin: Core-Module (Feature-Schalter)

> **Stand:** 2027-01-01 | **Version:** 4.5.3 | **Status:** Stable
> **Route:** `/admin/modules` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_modules`

## English (summary)

`/admin/modules` (`CMS/admin/modules.php` → `CMS/admin/modules/system/ModulesModule.php` → `CMS/admin/views/system/modules.php`) switches whole core feature areas on or off. Definitions live in `CMS\Services\CoreModuleService::MODULES`; states are stored in the settings group `core_modules`. A disabled module hides its pages in every sidebar profile. Groups and tile pages left empty disappear, so the optional groups SEO, AI services, members and subscriptions appear only while their module is active, or while a plugin places its menu there ([../ADMIN-MENU.md](../ADMIN-MENU.md)). Its admin entry points refuse access (`isAdminPageEnabled()`), and runtime features check `isModuleEnabled()`. Dependencies are resolved automatically; some modules mirror a legacy setting. All modules are active by default except `community` (the forum module, new in 4.2.0), which stays off until an administrator enables it; its code treats a module it cannot verify as off.

## Deutsch

### Module

| Slug | Bezeichnung | Admin-Seiten | Abhängigkeit | Legacy-Setting |
|---|---|---|---|---|
| `ai_services` | AI Services | `ai-services`, `ai-translation`, `ai-content-creator`, `ai-seo-creator`, `ai-settings` (+ Editor.js-Übersetzungs- und SEO-Endpunkte) | – | – |
| `seo` | SEO | `seo-dashboard`, `analytics`, `seo-audit`, `seo-meta`, `seo-social`, `seo-schema`, `seo-sitemap`, `seo-search-engines`, `seo-technical`, `seo-broken-links`, `seo-internal-links`, `redirect-manager`, `not-found-monitor` | – | – |
| `security` | Sicherheit | `antispam`, `firewall`, `security-audit` | – | – |
| `legal` | Recht | `legal-sites`, `cookie-manager`, `data-requests`, `privacy-requests`, `deletion-requests` | – | – |
| `member_dashboard` | Member Dashboard | alle `member-dashboard*`-Seiten | – | `member_dashboard_enabled` |
| `community` | Community | `community`, `community-structure`, `community-topics`, `community-queue`, `community-reports`, `community-sanctions`, `community-log`, `community-permissions`, `community-ranks`, `community-settings` | – | – |
| `performance` | Performance | `performance`, `performance-cache`, `-media`, `-database`, `-settings`, `-sessions` | – | – |
| `subscriptions` | Aboverwaltung Core | – | – | `subscription_enabled` |
| `subscription_admin_packages` | Pakete & Abo-Einstellungen | `packages` | `subscriptions` | – |
| `subscription_admin_orders` | Bestellungen & Zuweisung | `orders`, `payments`, `invoices` | `subscriptions` | – |
| `subscription_admin_settings` | Abo-Einstellungen | `subscription-settings` | `subscriptions` | – |
| `subscription_limits` | Paketlimits & Zugriffsgates | – | `subscriptions` | `subscription_limits_enabled` |
| `subscription_member_area` | Member-Abo-Bereich | – | `subscriptions` | `subscription_member_area_enabled` |
| `subscription_ordering` | Bestell- & Upgrade-Prozesse | – | `subscriptions` | `subscription_ordering_enabled` |
| `subscription_public_pricing` | Öffentliche Paketkommunikation | – | `subscriptions` | `subscription_public_pricing_enabled` |

Alle Module sind standardmäßig **aktiv**, mit einer Ausnahme: `community` (Forum, seit 4.2.0) ist standardmäßig **aus** und wird bei Bedarf unter `/admin/modules` oder im Installer (Schritt 3) eingeschaltet. Bestandsinstallationen behalten es nach dem Update ausgeschaltet, weil für `community` noch kein gespeicherter Zustand existiert. Die Abo-Untermodule sind hier nicht einzeln schaltbar (`toggleable = false`); sie folgen dem Modul `subscriptions` bzw. ihren Legacy-Settings unter `/admin/subscription-settings`.

### Wirkung eines deaktivierten Moduls

1. Die Seiten des Moduls verschwinden in jedem Sidebar-Profil. `AdminMenuService` prüft dafür je Menüeintrag `CoreModuleService::isAdminPageEnabled('<seite>')`. Leere Gruppen und Kachelseiten entfallen. Deshalb erscheinen die optionalen Gruppen *SEO*, *KI-Dienste*, *Mitgliederbereich* und *Abos* nur bei aktivem Modul. Ausnahme: Ein Plugin hat die Gruppe als Wunschplatz gewählt. Der Modulzustand ist Teil des Menü-Cache-Schlüssels, siehe [../ADMIN-MENU.md](../ADMIN-MENU.md#9-cache-und-sidebar-zustand).
2. Die Admin-Einstiege prüfen `CoreModuleService::isAdminPageEnabled('<seite>')` und verweigern den Zugriff.
3. Laufzeitfunktionen fragen `isModuleEnabled('<slug>')` ab, z. B.:
   - `seo` aus → keine erweiterten SEO-Felder im Editor,
   - `ai_services` aus → keine KI-Buttons im Editor, Endpunkte gesperrt,
   - `legal` aus → kein Cookie-Banner,
   - `subscription_ordering` aus → Checkout leitet auf `/` um,
   - `community` aus → `CommunityAccess::can()` lehnt jede Aktion mit `module_disabled` ab (auch für Administratoren); Community-Routen, Papierkorb, Datenschutz und Rechts-Hooks werden durch ihre jeweiligen Listener/Provider kontrolliert. Daten bleiben erhalten. Bei Störung der Community-Modulabfrage gilt das Modul als aus.
4. Daten bleiben erhalten; beim Wiedereinschalten ist alles wie vorher.

### Abfrage im Code

```php
use CMS\Services\CoreModuleService;

if (CoreModuleService::getInstance()->isModuleEnabled('seo')) {
    // SEO-spezifische Ausgabe
}
```

Unbekannte Slugs gelten in `CoreModuleService::isModuleEnabled()` aus Kompatibilitätsgründen als aktiv. Die Community fragt deshalb ausschließlich über `CMS\Services\Community\Support\CommunityModule::isEnabled()` ab: Es kennt den erlaubten Slug an einer Stelle, ruft den `CoreModuleService` und liefert bei jeder Ausnahme `false`. Damit ist der Community-Schalter fail-closed, ohne das etablierte „unbekannte Slugs aktiv“-Verhalten anderer Aufrufer global zu verändern.

### Verwandte Dokumente

[README.md](README.md) · [../subscription/SUBSCRIPTION-SYSTEM.md](../subscription/SUBSCRIPTION-SYSTEM.md) · [../README.md](../README.md)
