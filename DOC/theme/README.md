# 365CMS Projektdokumentation | Theme-Entwicklung: Übersicht

> **Stand:** 2026-12-13 | **Version:** 4.2.24 | **Referenz-Theme:** `cms-default` 1.1.1

## English (summary)

Documentation for building 365CMS themes. Themes live in `CMS/themes/<slug>/` and are rendered by `CMS\ThemeManager`. The shipped reference theme is **Meridian CMS Default** (`cms-default`, version 1.1.1). Start with [THEME-DEVELOPMENT.md](THEME-DEVELOPMENT.md) for the contract.

## Deutsch

| Dokument | Inhalt |
|---|---|
| [LEITFADEN.md](LEITFADEN.md) | **Einstieg:** Schritt-für-Schritt-Leitfaden: was wo liegt, wann der Core was lädt und ausgibt, Minimal-Theme zum Kopieren, Rezepte, häufige Fehler |
| [THEME-DEVELOPMENT.md](THEME-DEVELOPMENT.md) | Theme-Vertrag: Aufbau, `theme.json`, Templates und Daten, Hooks (`head`, `body_start`, `body_end`), CSP ohne Inline-Styles, Datenschutz, Customizer, Versionierung, zulässige Overrides der Community-Vorlagen (§10) |
| [DEVELOPMENT.md](DEVELOPMENT.md) | Praktischer Ablauf: Kopie von `cms-default`, lokale Entwicklung, Release-Prüfliste, Auslieferung |
| [COMPONENTS.md](COMPONENTS.md) | Templates, Partials und Helfer von `cms-default`, wiederverwendbare Core-Komponenten |
| [DESIGN-SYSTEM.md](DESIGN-SYSTEM.md) | Design-Tokens, Customizer-Zuordnung, Schriften, Admin-UI (Tabler) |
| [JAVASCRIPT.md](JAVASCRIPT.md) | `theme.js`, Core-Frontend-Skripte, CSP-Regeln |

### Admin-Seiten rund ums Theme

Theme-Verwaltung `/admin/themes`, Customizer `/admin/theme-editor`, Dateieditor `/admin/theme-explorer`, Menüs `/admin/menu-editor`, Landingpage `/admin/landing-page`, Schriften `/admin/font-manager`, siehe [../admin/themes-design/README.md](../admin/themes-design/README.md).
