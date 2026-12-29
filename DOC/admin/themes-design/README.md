# 365CMS Projektdokumentation | Admin: Themes & Gestaltung

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Stable

## English (summary)

This folder documents the admin group **Design**. It covers theme management, the theme customizer (`/admin/theme-editor`), the theme file explorer, menus, the landing page, the font manager, the CMS login page and the theme marketplace. All pages require role `admin` and capability `manage_settings`.

## Deutsch

### Menüpunkte

| Menüpunkt | Route | Dokument |
|---|---|---|
| Themes | `/admin/themes` | [MARKETPLACE.md](MARKETPLACE.md#theme-verwaltung-adminthemes) |
| Theme-Editor (Customizer des aktiven Themes) | `/admin/theme-editor` | [CUSTOMIZER.md](CUSTOMIZER.md) |
| Theme-Explorer (Dateieditor) | `/admin/theme-explorer` | [EDITOR.md](EDITOR.md) |
| Menüs | `/admin/menu-editor` | [MENUS.md](MENUS.md) |
| Landingpage | `/admin/landing-page` | [../landing-page/LANDING-PAGE.md](../landing-page/LANDING-PAGE.md) |
| Schriften | `/admin/font-manager` | [FONTS.md](FONTS.md) |
| Login-Seite | `/admin/cms-loginpage` | [CMS-LOGINPAGE.md](CMS-LOGINPAGE.md) |
| Theme-Marktplatz | `/admin/theme-marketplace` (nur wenn `marketplace_enabled`) | [MARKETPLACE.md](MARKETPLACE.md) |

### Weiterleitungen und Alt-Routen

| Alte Route | Ziel |
|---|---|
| `/admin/design-settings` | `/admin/theme-editor` ([CUSTOMIZER.md](CUSTOMIZER.md)) |
| `/admin/theme-settings` | `/admin/settings` |
| `/admin/theme-customizer` | `/admin/theme-editor` |
| `/admin/menus` | `/admin/menu-editor` |
| `/admin/fonts-local` | `/admin/font-manager` |

### Mitgeliefertes Theme

`CMS/themes/cms-default/`, „Meridian CMS Default“, Version **1.2.0** (`theme.json`, setzt 365CMS 4.3.6 voraus). Es bringt einen eigenen Customizer (`admin/customizer.php`) mit zehn Bereichen ([CUSTOMIZER.md](CUSTOMIZER.md)) und registriert acht Menüpositionen. Die Editor.js-Blöcke „Zeitleiste“ und „Vorfallsanzeige“ bringen eigene Stylesheets mit (`assets/css/timeline.css`, `incidents.css`), die nur auf Seiten mit dem Block geladen werden und die Akzentfarbe des Themes übernehmen ([../pages-posts/TIMELINE.md](../pages-posts/TIMELINE.md), [../pages-posts/INCIDENTS.md](../pages-posts/INCIDENTS.md)). Entwicklung eigener Themes: [../../theme/THEME-DEVELOPMENT.md](../../theme/THEME-DEVELOPMENT.md).

### Hinweis zu DASHBOARD-WIDGETS.md

Die Widget-Konfiguration des Mitglieder-Dashboards gehört fachlich zum Bereich *Mitglieder-Dashboard*. [DASHBOARD-WIDGETS.md](DASHBOARD-WIDGETS.md) verweist dorthin.
